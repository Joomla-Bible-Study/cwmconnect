<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use Joomla\CMS\Log\Log;
use CWM\Component\Cwmconnect\Administrator\Helper\PcLockedFields;
use CWM\Component\Cwmconnect\Site\Service\DirectoryPdfCopies;
use CWM\Component\Cwmconnect\Administrator\Service\Image\ImageVariants;
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\DatabaseMemberPairing;
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Exception\ConfigurationException;
use CWM\Component\Cwmconnect\Administrator\Service\Privacy\DatabasePrivacySuppressions;
use CWM\Component\Cwmconnect\Administrator\Service\Search\FinderSearchIndex;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Single source of truth for "run one Planning Center sync pass". Builds the
 * fully-wired {@see SyncEngine} from component params and orchestrates the three
 * steps the admin Control Panel performs — campus refresh, people sync, office
 * list tagging — returning the {@see SyncReport}.
 *
 * Self-bootstrapping (resolves the database from the global container and reads
 * `com_cwmconnect` params) so it can run from any entry point that is not the
 * component's own DI scope: the admin AJAX controller, the `cwmconnect:sync`
 * CLI command, and the scheduled-task plugin all call {@see runFull()}.
 *
 * @since  2.0.0
 */
final class SyncRunner
{
    /**
     * @param   DatabaseInterface  $db      Joomla database.
     * @param   Registry           $params  `com_cwmconnect` component params.
     *
     * @since   2.0.0
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Registry $params,
    ) {}

    /**
     * Build a runner from the global container + component params.
     *
     * @return  self
     *
     * @since   2.0.0
     */
    public static function create(): self
    {
        return new self(
            Factory::getContainer()->get(DatabaseInterface::class),
            ComponentHelper::getParams('com_cwmconnect'),
        );
    }

    /**
     * Run one full sync pass: campus refresh (best-effort) → people sync →
     * office-list tagging (best-effort). The people sync is the point; the
     * auxiliary steps never abort it.
     *
     * @param   \Closure|null  $onProgress  Called after each PC page with
     *                                       (pagesCompleted, totalSeen, phase).
     *
     * @return  SyncReport  The people-sync report.
     *
     * @throws  ConfigurationException  When PC is not configured (empty token).
     *
     * @since   2.0.0
     */
    public function runFull(?\Closure $onProgress = null, bool $includePhotos = true): SyncReport
    {
        // Auxiliary: refresh campus data (cover church name/address) from PC.
        try {
            $this->buildCampusSync()->run();
        } catch (\Throwable) {
            // Campus sync is best-effort; the people sync is the point.
        }

        $report = $this->buildEngine()->run($this->membershipStatuses(), $onProgress, $includePhotos);

        // Tag members with their church office from the configured PC office
        // lists (Elders, Deacons…). Best-effort.
        try {
            $officeLists = $this->officeLists();

            if ($officeLists !== []) {
                new OfficeListSync($this->buildClient(), $this->db)->run($officeLists);
            }
        } catch (\Throwable) {
            // Office-list tagging must not abort the people sync.
        }

        // Members' hide choices follow what they share in Church Center, or
        // get their own back once the church stops. Best-effort: a failure
        // leaves the choices as they were.
        try {
            new DirectorySharingSync($this->buildClient(), $this->db, new FinderSearchIndex($this->db))
                ->run(PcLockedFields::sharingEnabled());
        } catch (\Throwable $e) {
            Log::add('Church Center sharing was not applied: ' . $e->getMessage(), Log::WARNING, 'com_cwmconnect');
        }

        // The prepared copies of the printed directory may hold what the sync changed.
        DirectoryPdfCopies::purgeAll();

        return $report;
    }

    /**
     * Run one slice of the avatar pass, resuming from `$resumeUrl`.
     *
     * Companion to {@see self::runFull()} called with `$includePhotos = false`:
     * the member sync lands a usable directory in seconds, and this fills the
     * photos in behind it without any single request running long enough to be
     * cut off by a proxy or `max_execution_time`.
     *
     * @param   float          $timeBudget  Seconds to work for before yielding.
     * @param   string|null    $resumeUrl   Cursor from the previous slice, or null to start.
     * @param   \Closure|null  $onProgress  fn(int $pages, int $seen, string $phase)
     *
     * @return  array{report: SyncReport, nextUrl: string|null, pages: int}
     *
     * @since   2.0.0
     */
    public function runPhotoPass(
        float $timeBudget = 10.0,
        ?string $resumeUrl = null,
        ?\Closure $onProgress = null,
    ): array {
        return $this->buildEngine()->runPhotoPass($timeBudget, $resumeUrl, $onProgress);
    }

    /**
     * The membership-status filter from component params, normalised to a list.
     *
     * @return  list<string>
     *
     * @since   2.0.0
     */
    public function membershipStatuses(): array
    {
        $raw = $this->params->get('pc_membership_statuses', []);

        if (\is_array($raw)) {
            return array_values(array_filter($raw));
        }

        $out = [];

        foreach (preg_split('/\r\n|\r|\n/', (string) $raw) ?: [] as $line) {
            if (($line = trim($line)) !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * Build the authenticated PC client from component params.
     *
     * @return  Client
     *
     * @throws  ConfigurationException  When the personal access token is empty.
     *
     * @since   2.0.0
     */
    public function buildClient(): Client
    {
        $token   = (string) $this->params->get('pc_personal_access_token', '');
        $appId   = (string) $this->params->get('pc_application_id', '');

        if ($token === '') {
            throw new ConfigurationException(
                'Planning Center is not configured: personal access token is empty.',
            );
        }

        return new Client(
            http: Client::createHttp(),
            personalAccessToken: $token,
            applicationId: $appId,
            baseUrl: Client::configuredBaseUrl(),
        );
    }

    /**
     * Build the fully-wired people-sync engine.
     *
     * @return  SyncEngine
     *
     * @throws  ConfigurationException  When PC is not configured.
     *
     * @since   2.0.0
     */
    public function buildEngine(): SyncEngine
    {
        // PC field-definition slugs are admin-configurable (custom fields differ
        // per org); a blank value disables that role.
        $roleFieldSlugs = [
            'board'          => (string) $this->params->get('pc_field_board', PersonMapper::DEFAULT_ROLE_FIELDS['board']),
            'positions'      => (string) $this->params->get('pc_field_positions', PersonMapper::DEFAULT_ROLE_FIELDS['positions']),
            'ministry_teams' => (string) $this->params->get('pc_field_ministry_teams', PersonMapper::DEFAULT_ROLE_FIELDS['ministry_teams']),
            'leader'         => (string) $this->params->get('pc_field_leader', PersonMapper::DEFAULT_ROLE_FIELDS['leader']),
        ];

        $searchIndex     = new FinderSearchIndex($this->db);
        $photoRoot       = JPATH_ROOT . '/media/com_cwmconnect/photos';
        $personNames     = PhotoFileNames::forSite(PhotoFileNames::PERSON);
        $householdNames  = PhotoFileNames::forSite(PhotoFileNames::HOUSEHOLD);

        return new SyncEngine(
            client: $this->buildClient(),
            repository: new DatabaseMemberRepository(
                $this->db,
                MemberGroupSync::configured($this->db),
                new CachedPhotos($photoRoot, $personNames),
                $searchIndex,
            ),
            mapper: new PersonMapper($roleFieldSlugs, (int) $this->params->get('member_access', 2)),
            fieldMapRepo: new DatabaseFieldMapRepository($this->db),
            fieldWriter: new DatabaseCustomFieldWriter($this->db),
            photoCache: new MediaPhotoCache(
                http: HttpFactory::getHttp(MediaPhotoCache::httpOptions()),
                cacheRoot: $photoRoot,
                names: $personNames,
            ),
            pairing: new DatabaseMemberPairing($this->db, MemberGroupSync::configured($this->db)),
            households: new DatabaseHouseholdRepository(
                $this->db,
                new CachedHouseholdPhotos($photoRoot, $householdNames),
                (int) $this->params->get('member_access', 2),
            ),
            householdPhotoCache: new MediaPhotoCache(
                http: HttpFactory::getHttp(MediaPhotoCache::httpOptions()),
                cacheRoot: $photoRoot . '/households',
                names: $householdNames,
                variants: new ImageVariants(whole: true),
            ),
            suppressions: new DatabasePrivacySuppressions(
                $this->db,
                new CachedPhotos($photoRoot, $personNames),
                $searchIndex,
            ),
            searchIndex: $searchIndex,
        );
    }

    /**
     * Build the campus-sync service.
     *
     * @return  CampusSync
     *
     * @throws  ConfigurationException  When PC is not configured.
     *
     * @since   2.0.0
     */
    public function buildCampusSync(): CampusSync
    {
        return new CampusSync(
            client: $this->buildClient(),
            mapper: new CampusMapper(),
            repository: new DatabaseCampusRepository($this->db),
        );
    }

    /**
     * Parse the configured PC office-list → role mapping (the `pdf_officer_lists`
     * subform) into a `list id => role label` array. Rows missing a list id or
     * role are dropped.
     *
     * @return  array<int, string>
     *
     * @since   2.0.0
     */
    public function officeLists(): array
    {
        $out = [];

        foreach ((array) $this->params->get('pdf_officer_lists', []) as $row) {
            $row    = (array) $row;
            $listId = (int) ($row['list_id'] ?? 0);
            $role   = trim((string) ($row['role'] ?? ''));

            if ($listId > 0 && $role !== '') {
                $out[$listId] = $role;
            }
        }

        return $out;
    }
}
