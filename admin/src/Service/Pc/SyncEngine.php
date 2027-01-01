<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberPairingInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Exception\PcException;
use CWM\Component\Cwmconnect\Administrator\Service\Privacy\PrivacySuppressionsInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Search\SearchIndexInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Orchestrates one Planning Center sync pass: paginated fetch → per-row
 * map + upsert → sweep step → report.
 *
 * Spec mapping:
 *  - §5.3 Per-person sync: each PC person → PersonMapper → repo upsert
 *  - §5.4 Sweep step:      after a complete page walk, delete any local rows whose
 *                          pc_person_id wasn't seen this run
 *  - §5.5 Audit:           caller (controller / scheduled task) logs the
 *                          returned {@see SyncReport} to com_actionlogs.
 *                          The engine itself only emits PSR-3 info/error via
 *                          the injected logger.
 *
 * Phase C scope: people + status filter only.
 * Phase D extends this with custom-field writes:
 *  - `field_data` + `field_data.field_definition` requested via `?include=`
 *  - {@see PersonMapper::extractFieldData()} pulls the (pc_field_id, value)
 *    pairs off each person
 *  - {@see FieldMapRepositoryInterface} resolves each pc_field_id to a
 *    Joomla custom-field id (admin-managed mapping table)
 *  - {@see CustomFieldWriterInterface} makes each mapped field hold what
 *    Planning Center does, clearing one it holds nothing for once the run
 *    shows Planning Center still returns that field
 *
 * Phase E adds avatar caching:
 *  - {@see PersonMapper::extractAvatarUrl()} pulls the `avatar` URL
 *  - {@see PhotoCacheInterface} downloads + caches under
 *    `media/com_cwmconnect/photos/{pc_person_id}.<ext>` when the URL hash
 *    differs from the stored `image_hash`
 *  - The new (relative path, hash) is written back via
 *    {@see MemberRepositoryInterface::updateImageByPcPersonId()}.
 *
 * Phase H adds identity-binding pair attempts (spec §8.2 trigger #1):
 *  - After each per-person upsert, when the row is unpaired and the PC
 *    person has an email, {@see MemberPairingInterface} looks up the
 *    matching unblocked Joomla user and binds `user_id`. Ambiguous and
 *    no-match emails are silently skipped — there's no error to log.
 *
 * Household + campus FK resolution remain deferred to later phases.
 *
 * @since  2.0.0
 */
final class SyncEngine
{
    /**
     * Max pages we'll walk in a single run. Defensive guard so a runaway
     * `links.next` chain (PC bug / corrupted response) doesn't loop forever.
     * For a ~1000-person org this is 10x headroom at the default per_page=100.
     *
     * @since  2.0.0
     */
    private const MAX_PAGES = 200;

    /**
     * Page size for {@see self::runPhotoPass()}.
     *
     * Much smaller than the sync's 100, because the time budget can only be
     * honoured *between* pages — a page is fetched and worked in full before
     * the clock is consulted again. At roughly 0.7s per avatar download, a
     * 100-person page is ~70 seconds of work that no budget can interrupt,
     * which is exactly the timeout this pass exists to avoid. Twelve keeps the
     * worst-case overrun to about 8 seconds at the cost of a few more API
     * calls, which are free by comparison.
     *
     * @since  2.0.0
     */
    private const PHOTO_PAGE_SIZE = 12;

    /**
     * Includes we pass to PC. `field_data` + `field_data.field_definition`
     * land in Phase D so {@see PersonMapper::extractFieldData()} has the
     * full FieldDatum + its FieldDefinition relationship in `included`.
     * Households / primary_campus FK resolution still defers to a later
     * phase but stay requested so the response shape is stable.
     * `social_profiles` lands the member's PC SocialProfile resources
     * (site + url) so {@see PersonMapper::map()} can store them as `pc_social`.
     *
     * @since  2.0.0
     */
    private const PEOPLE_INCLUDES = 'emails,phone_numbers,addresses,households,primary_campus,field_data,field_data.field_definition,social_profiles';

    /**
     * Per-run cache for the PC→Joomla field mapping table. Loaded lazily on
     * the first person that carries any field_data so a sync with no
     * mapped fields never pays the lookup cost.
     *
     * @var    array<int, array{id: int, pc_field_id: int, pc_field_slug: string, pc_field_name: string, joomla_field_id: int}>|null
     * @since  2.0.0
     */
    private ?array $fieldMapCache = null;

    /**
     * Per-run: the Planning Center fields someone in the run held a value for.
     *
     * @var    array<int, true>
     * @since  2.0.0
     */
    private array $heldFields = [];

    /**
     * Per-run: by PC person id, the mapped fields they held nothing for, which
     * {@see self::clearUnheldFields()} clears once the run is over.
     *
     * @var    array<int, array{memberId: int, fields: array<int, int>}>
     * @since  2.0.0
     */
    private array $unheldFields = [];

    /**
     * Constructor.
     *
     * @param   Client                              $client          Authenticated PC client.
     * @param   MemberRepositoryInterface           $repository      Member persistence.
     * @param   PersonMapper                        $mapper          Pure PC→row mapper.
     * @param   FieldMapRepositoryInterface|null    $fieldMapRepo    Phase D: PC→Joomla
     *                                                                 custom-field mappings.
     *                                                                 Null = custom-field
     *                                                                 sync is skipped this
     *                                                                 run (Phase C parity).
     * @param   CustomFieldWriterInterface|null     $fieldWriter     Phase D: writer for
     *                                                                 custom-field values.
     *                                                                 Required when
     *                                                                 `$fieldMapRepo` is
     *                                                                 supplied; null
     *                                                                 otherwise.
     * @param   PhotoCacheInterface|null            $photoCache      Phase E: member avatar
     *                                                                 cache. Null skips photos.
     * @param   MemberPairingInterface|null         $pairing         Phase H: email-match
     *                                                                 user pairing. Null skips.
     * @param   HouseholdRepositoryInterface|null   $households      Household → family-unit
     *                                                                 linkage. Null skips.
     * @param   PhotoCacheInterface|null            $householdPhotoCache  Family-photo cache for
     *                                                                 household avatars. Null skips.
     * @param   LoggerInterface                     $logger          Optional PSR-3 logger.
     * @param   PrivacySuppressionsInterface|null   $suppressions    People removed under a
     *                                                                 privacy request, whom the
     *                                                                 sync must not refill.
     *                                                                 Null skips the check.
     * @param   SearchIndexInterface|null           $searchIndex     Smart Search, told about
     *                                                                 each member the run
     *                                                                 changed. Null skips it.
     *
     * @since   2.0.0
     */
    public function __construct(
        private readonly Client $client,
        private readonly MemberRepositoryInterface $repository,
        private readonly PersonMapper $mapper,
        private readonly ?FieldMapRepositoryInterface $fieldMapRepo = null,
        private readonly ?CustomFieldWriterInterface $fieldWriter = null,
        private readonly ?PhotoCacheInterface $photoCache = null,
        private readonly ?MemberPairingInterface $pairing = null,
        private readonly ?HouseholdRepositoryInterface $households = null,
        private readonly ?PhotoCacheInterface $householdPhotoCache = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?PrivacySuppressionsInterface $suppressions = null,
        private readonly ?SearchIndexInterface $searchIndex = null,
    ) {}

    /**
     * Run one sync pass. Always returns a report — failures are captured
     * per-person rather than thrown out, so a single bad payload doesn't
     * abort the whole run (spec §5.5).
     *
     * Auth / config / transport failures encountered while *starting* the
     * walk (e.g. token rejected before the first page lands) do throw,
     * because they mean "the run never began."
     *
     * @param   list<string>   $membershipStatuses  Values to pass to PC via
     *                                               `where[membership]`. Empty
     *                                               list = no filter (include
     *                                               all statuses; not
     *                                               recommended).
     * @param   \Closure|null  $onProgress          Called after each PC page
     *                                               with (int $pagesCompleted,
     *                                               int $totalSeen, string
     *                                               $phase). Null = no
     *                                               progress reporting.
     *
     * @return  SyncReport
     *
     * @throws  PcException  Only for fatal start-up failures (auth/transport);
     *                       per-person failures land in the report.
     *
     * @since   2.0.0
     */
    public function run(
        array $membershipStatuses = [],
        ?\Closure $onProgress = null,
        bool $includePhotos = true,
    ): SyncReport {
        $report      = new SyncReport();
        $seenIds     = [];
        $nextUrl     = null;
        $pagesWalked = 0;

        $this->heldFields   = [];
        $this->unheldFields = [];
        $capped             = false;

        $this->logger->info('PC sync started.', ['statuses' => $membershipStatuses]);

        // Discovery pass: which households contain a qualifying member? Their
        // children get pulled in below even when their own membership status
        // wouldn't qualify (e.g. a Member's "Regular Attender" child). Adults
        // must qualify themselves.
        if ($onProgress !== null) {
            $onProgress(0, 0, 'preparing');
        }

        $memberHouseholds = $this->discoverMemberHouseholds($membershipStatuses);

        do {
            $pagesWalked++;

            if ($pagesWalked > self::MAX_PAGES) {
                $this->logger->warning('PC sync hit MAX_PAGES guard.', ['pages' => $pagesWalked]);
                $report->recordError(null, \sprintf('Pagination cap reached at %d pages, so nobody was deleted.', self::MAX_PAGES));
                $capped = true;

                break;
            }

            $page = $nextUrl === null
                ? $this->fetchFirstPage($membershipStatuses)
                : $this->client->getJsonAbsolute($nextUrl);

            $data     = \is_array($page['data'] ?? null) ? $page['data'] : [];
            $included = \is_array($page['included'] ?? null) ? $page['included'] : [];

            // A page with no custom-field value at all is likelier a response
            // without them than a page of people who have none: nobody on it
            // has a mapped field cleared.
            $clearsFields = \in_array('FieldDatum', array_column($included, 'type'), true);

            foreach ($data as $person) {
                if (!\is_array($person)) {
                    $report->recordError(null, 'Skipping non-array entry in PC response data.');
                    continue;
                }

                if (!$this->personIncluded($person, $membershipStatuses, $memberHouseholds)) {
                    continue;
                }

                $report->seen++;

                $pcPersonId = isset($person['id']) ? (int) $person['id'] : null;

                // Read per person, not once per run, so a removal made while
                // this run is going is seen before the person is written.
                $released = $pcPersonId !== null ? $this->suppressions?->stateOf($pcPersonId) : null;

                // Removed under a privacy request: nothing from Planning Center is
                // written for them, and their row is erased again in case a run
                // overlapping the removal wrote to it. They still count as seen,
                // so the sweep keeps the blanked row they are restored from.
                if ($released === false) {
                    $seenIds[] = $pcPersonId;
                    $report->suppressed++;

                    try {
                        $this->suppressions?->ensureRemoved($pcPersonId);
                    } catch (\Throwable $e) {
                        $report->recordError($pcPersonId, $e->getMessage());
                    }

                    continue;
                }

                try {
                    $attrs = $this->mapper->map($person, $included);

                    if ($this->households !== null) {
                        $funitid = $this->linkHousehold($person, $included, $report);

                        if ($funitid !== null) {
                            $attrs['funitid'] = $funitid;
                            $report->householdsLinked++;
                        } elseif ($this->mapper->belongsToNoHousehold($person)) {
                            // Planning Center lists no household for them any
                            // more, so they leave the one they were in, which
                            // goes too if they were its last member.
                            $attrs['funitid'] = 0;
                        }
                    }

                    $outcome = $this->repository->upsertByPcPersonId($attrs);

                    match ($outcome) {
                        UpsertOutcome::Added                             => $report->added++,
                        UpsertOutcome::Updated, UpsertOutcome::Unchanged => $report->updated++,
                        UpsertOutcome::Unarchived                        => $report->unarchived++,
                    };

                    if ($pcPersonId !== null && $pcPersonId > 0) {
                        $seenIds[] = $pcPersonId;

                        // Released from a privacy removal: the row is refilled
                        // now, so list them again and forget the suppression.
                        if ($released === true) {
                            $this->suppressions?->completeRestore($pcPersonId);
                            $report->restored++;
                        }

                        $fieldsChanged = $this->writeCustomFields($pcPersonId, $person, $included, $report, $clearsFields);

                        // Photos are the whole cost of a first sync — 544
                        // downloads plus variant generation accounted for
                        // ~400 of the 415 seconds it took to import 540
                        // members, against 16 seconds for the same members
                        // with photos already cached. Skipping them here lets
                        // the directory be usable in seconds; runPhotoPass()
                        // fills them in afterwards, resumably.
                        if ($includePhotos) {
                            $this->cacheAvatar($pcPersonId, $person, $report);
                        }

                        $this->tryPairByEmail($pcPersonId, $attrs, $report);

                        // Smart Search keeps its own copy of each member: refresh it
                        // once this person's writes are done, if any changed something.
                        if ($outcome !== UpsertOutcome::Unchanged || $released === true || $fieldsChanged) {
                            $this->refreshSearchIndex($pcPersonId, $report);
                        }
                    }
                } catch (\Throwable $e) {
                    $report->recordError($pcPersonId, $e->getMessage());
                    $this->logger->error('PC sync error on person.', [
                        'pcPersonId' => $pcPersonId,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }

            if ($onProgress !== null) {
                $onProgress($pagesWalked, $report->seen, 'fetching');
            }

            $nextUrl = $this->extractNextLink($page);
        } while ($nextUrl !== null);

        $this->clearUnheldFields($report);

        // Only a walk to the end of Planning Center's list shows who has left:
        // the people a capped run didn't reach are still there.
        if (!$capped) {
            if ($onProgress !== null) {
                $onProgress($pagesWalked, $report->seen, 'sweeping');
            }

            try {
                $report->deleted = $this->repository->deleteMissingPcPersonIds(
                    array_values(array_unique($seenIds)),
                );
            } catch (\Throwable $e) {
                $report->recordError(null, 'Sweep step failed: ' . $e->getMessage());
                $this->logger->error('PC sync sweep failed.', ['error' => $e->getMessage()]);
            }

            // The households left with nobody in them go too: their last member
            // left Planning Center or moved to another household. A run that saw
            // nobody changes nothing, as with the members.
            if ($this->households !== null && $seenIds !== []) {
                try {
                    $report->householdsRemoved = $this->households->deleteEmpty();
                } catch (\Throwable $e) {
                    $report->recordError(null, 'Household sweep failed: ' . $e->getMessage());
                    $this->logger->error('PC sync household sweep failed.', ['error' => $e->getMessage()]);
                }
            }
        }

        $report->finish();

        $this->logger->info('PC sync finished.', $report->toArray());

        return $report;
    }

    /**
     * Fetch avatars for people already imported, resumably.
     *
     * Split out of {@see self::run()} because photos are the entire cost of a
     * first sync: importing 540 members took 415 seconds with 544 photos to
     * fetch, and 16 seconds once they were cached. Running them separately
     * means the directory is usable within seconds of a sync and the slow part
     * fills in behind it.
     *
     * Re-walks the PC pages rather than reading a queue of pending avatars.
     * That costs ~16 extra API calls for 800 people — nothing beside the
     * downloads — and avoids a schema change to carry pending URLs, which
     * matters while update SQL is not reliably applied to existing installs
     * (see issue #188). Deciding what to fetch stays exactly where it already
     * was: {@see MediaPhotoCache::cache()} compares PC's avatar URL against
     * the stored `image_hash` and returns early when unchanged.
     *
     * Stops once `$timeBudget` seconds have elapsed and returns the cursor to
     * resume from, so no single request outlives a proxy timeout. A caller
     * that wants the whole thing in one go can pass a large budget.
     *
     * @param   float          $timeBudget  Seconds to work for before yielding.
     * @param   string|null    $resumeUrl   Cursor from a previous call, or null to start.
     * @param   \Closure|null  $onProgress  fn(int $pagesWalked, int $peopleSeen, string $phase)
     *
     * @return  array{report: SyncReport, nextUrl: string|null, pages: int}
     *          `nextUrl` is null when the walk finished.
     *
     * @throws  PcException  Only for fatal transport/auth failures.
     *
     * @since   2.0.0
     */
    public function runPhotoPass(
        float $timeBudget = 10.0,
        ?string $resumeUrl = null,
        ?\Closure $onProgress = null,
    ): array {
        $report     = new SyncReport();
        $started    = microtime(true);
        $nextUrl    = $resumeUrl;
        $pages      = 0;
        $first      = $resumeUrl === null;

        do {
            if ($pages > self::MAX_PAGES) {
                $this->logger->warning('PC photo pass hit MAX_PAGES guard.', ['pages' => $pages]);
                $report->recordError(null, \sprintf('Pagination cap reached at %d pages.', self::MAX_PAGES));
                $nextUrl = null;

                break;
            }

            $page = $first
                ? $this->client->getJson('/people/v2/people', [
                    'include'       => self::PEOPLE_INCLUDES,
                    'per_page'      => (string) self::PHOTO_PAGE_SIZE,
                    'where[status]' => 'active',
                ])
                : $this->client->getJsonAbsolute((string) $nextUrl);

            $first = false;
            $pages++;

            foreach (\is_array($page['data'] ?? null) ? $page['data'] : [] as $person) {
                if (!\is_array($person)) {
                    continue;
                }

                $report->seen++;
                $pcPersonId = (int) ($person['id'] ?? 0);

                // Removed under a privacy request: their blanked row exists, but
                // their photo must not come back with it.
                if ($pcPersonId <= 0 || $this->suppressions?->stateOf($pcPersonId) === false) {
                    continue;
                }

                try {
                    // Only fetch for people the member sync actually imported.
                    // PC is walked unfiltered here (the membership filter needs
                    // the household-discovery pass to be meaningful), so
                    // without this the pass downloads an avatar for every
                    // active person in the organisation — 257 wasted downloads
                    // out of 797 on the reference account, for people who have
                    // no row to attach them to. The write itself is keyed on
                    // pc_person_id and would have been a no-op; the download
                    // is what costs.
                    if ($this->repository->findIdByPcPersonId($pcPersonId) === null) {
                        continue;
                    }

                    $this->cacheAvatar($pcPersonId, $person, $report);
                } catch (\Throwable $e) {
                    $report->recordError($pcPersonId, $e->getMessage());
                    $this->logger->error('PC photo pass error on person.', [
                        'pcPersonId' => $pcPersonId,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }

            $nextUrl = $this->extractNextLink($page);

            if ($onProgress !== null) {
                $onProgress($pages, $report->seen, 'photos');
            }
        } while ($nextUrl !== null && (microtime(true) - $started) < $timeBudget);

        $report->finish();

        return ['report' => $report, 'nextUrl' => $nextUrl, 'pages' => $pages];
    }

    /**
     * Discovery pass: collect every PC household id that contains at least one
     * qualifying member, so the main pass can also import their children
     * whose own membership status wouldn't qualify.
     *
     * Walks the active people WITHOUT includes — only the household
     * relationship ids are needed — so it's a light, fast pass. An empty
     * status list means "no membership filter," so household expansion is moot
     * and we return an empty set.
     *
     * @param   list<string>  $membershipStatuses  Qualifying membership values.
     *
     * @return  array<string, true>  Set of qualifying PC household ids.
     *
     * @since   2.0.0
     */
    private function discoverMemberHouseholds(array $membershipStatuses): array
    {
        if ($membershipStatuses === []) {
            return [];
        }

        $households = [];
        $nextUrl    = null;
        $pages      = 0;

        do {
            $pages++;

            if ($pages > self::MAX_PAGES) {
                break;
            }

            // include=households is required: without it PCO returns
            // relationships.households.data = null, so a person's household
            // ids can't be read. We only need the linkage, not the Household
            // resources, but the include is what populates it.
            $page = $nextUrl === null
                ? $this->client->getJson('/people/v2/people', ['per_page' => '100', 'where[status]' => 'active', 'include' => 'households'])
                : $this->client->getJsonAbsolute($nextUrl);

            foreach (\is_array($page['data'] ?? null) ? $page['data'] : [] as $person) {
                if (!\is_array($person)) {
                    continue;
                }

                $membership = (string) ($person['attributes']['membership'] ?? '');

                if (!\in_array($membership, $membershipStatuses, true)) {
                    continue;
                }

                foreach ($this->mapper->householdRefIds($person) as $householdId) {
                    $households[$householdId] = true;
                }
            }

            $nextUrl = $this->extractNextLink($page);
        } while ($nextUrl !== null);

        return $households;
    }

    /**
     * Should this person be imported? A person qualifies when they directly
     * hold a configured membership status, OR they share a PC household with
     * someone who does (the household-expansion policy). An empty status list
     * imports everyone active.
     *
     * @param   array<string, mixed>  $person             PC Person row.
     * @param   list<string>          $membershipStatuses Qualifying values.
     * @param   array<string, true>   $memberHouseholds   Qualifying household ids.
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    private function personIncluded(array $person, array $membershipStatuses, array $memberHouseholds): bool
    {
        if ($membershipStatuses === []) {
            return true;
        }

        $membership = (string) ($person['attributes']['membership'] ?? '');

        if (\in_array($membership, $membershipStatuses, true)) {
            return true;
        }

        // A non-member comes in only as a member's child. A non-member adult,
        // such as a visiting spouse, isn't listed as part of the family.
        if (!$this->mapper->isChild($person)) {
            return false;
        }

        foreach ($this->mapper->householdRefIds($person) as $householdId) {
            if (isset($memberHouseholds[$householdId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the person's PC household to a local family-unit id, upserting
     * the family-unit row on the way. Returns null when the person has no
     * household (or its resource wasn't included on this page). Failures are
     * recorded on the report rather than thrown — a bad household must not
     * abort the member sync.
     *
     * @param   array<string, mixed>             $person    Raw PC Person row.
     * @param   array<int, array<string, mixed>> $included  JSON:API included.
     * @param   SyncReport                       $report    Mutated in-place.
     *
     * @return  int|null  Local `#__cwmconnect_familyunit.id`, or null.
     *
     * @since   2.0.0
     */
    private function linkHousehold(array $person, array $included, SyncReport $report): ?int
    {
        try {
            $mapped = $this->mapper->extractHousehold($person, $included);

            if ($mapped === null) {
                return null;
            }

            $funitid = $this->households->upsertByPcHouseholdId($mapped);
            $this->cacheHouseholdAvatar((int) $mapped['pc_household_id'], (string) ($mapped['avatar'] ?? ''), $report);

            return $funitid;
        } catch (\Throwable $e) {
            $report->recordError(
                isset($person['id']) ? (int) $person['id'] : null,
                'Household link failed: ' . $e->getMessage(),
            );

            return null;
        }
    }

    /**
     * Download + cache a household's family photo (and its web variants) when
     * one is configured, stamping the family-unit row. No-op without a
     * household photo cache, or for households with no uploaded photo (the
     * cache skips generated `-square.png` placeholders). Best-effort: failures
     * land on the report and never abort the run. Idempotent across the many
     * members of a household — the hash check makes re-encounters a no-op.
     *
     * @param   int         $pcHouseholdId  PC household id (filename stem).
     * @param   string      $avatarUrl      The household `avatar` URL, or ''.
     * @param   SyncReport  $report         Mutated in-place.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function cacheHouseholdAvatar(int $pcHouseholdId, string $avatarUrl, SyncReport $report): void
    {
        if ($this->householdPhotoCache === null || $this->households === null || $pcHouseholdId <= 0 || $avatarUrl === '') {
            return;
        }

        try {
            $currentHash = $this->households->findImageHashByPcHouseholdId($pcHouseholdId);
            $result      = $this->householdPhotoCache->cache($pcHouseholdId, $avatarUrl, $currentHash);

            if ($result === null) {
                return;
            }

            if ($result->downloaded) {
                $this->households->updateImageByPcHouseholdId($pcHouseholdId, $result->relativePath, $result->hash);
                $report->photosDownloaded++;
            } else {
                $report->photosUnchanged++;
            }
        } catch (\Throwable $e) {
            $report->recordError(null, 'Household photo cache failed: ' . $e->getMessage());
            $this->logger->error('PC sync household photo error.', [
                'pcHouseholdId' => $pcHouseholdId,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    /**
     * Phase D: per-person custom-field write step. No-op when the engine
     * was constructed without a mapping repo + writer (Phase C parity).
     *
     * Every mapped field gets the values Planning Center holds for the person,
     * one per checked option of a checkboxes field. Planning Center owns mapped
     * fields, which the admin form shows read-only, so one they hold nothing
     * for is noted to be cleared at the end of the run: see
     * {@see self::clearUnheldFields()}.
     *
     * Mapping-table lookup is cached for the duration of the run: a single
     * org typically has <50 PC custom fields, so loading the full mapping
     * once and reusing it across pages is cheaper than re-querying per
     * person. A failed write doesn't abort the run: it's appended to the
     * report.
     *
     * @param   int                                $pcPersonId
     * @param   array<string, mixed>               $person        Raw PC Person row.
     * @param   array<int, array<string, mixed>>   $included      JSON:API included.
     * @param   SyncReport                         $report        Mutated in-place.
     * @param   bool                               $clearsFields  Whether a mapped field the
     *                                                            person has no value for may
     *                                                            be cleared, or is left as it is.
     *
     * @return  bool  Whether a stored value changed.
     *
     * @since   2.0.0
     */
    private function writeCustomFields(int $pcPersonId, array $person, array $included, SyncReport $report, bool $clearsFields): bool
    {
        if ($this->fieldMapRepo === null || $this->fieldWriter === null) {
            return false;
        }

        $this->fieldMapCache ??= $this->fieldMapRepo->allKeyedByPcFieldId();

        if ($this->fieldMapCache === []) {
            return false;
        }

        $held = [];

        foreach ($this->mapper->extractFieldData($person, $included) as $datum) {
            $held[$datum['pc_field_id']][] = $datum['value'];
        }

        $values = [];
        $unheld = [];

        foreach ($this->fieldMapCache as $pcFieldId => $mapping) {
            if (isset($held[$pcFieldId])) {
                $values[$mapping['joomla_field_id']] = $held[$pcFieldId];
                $this->heldFields[$pcFieldId]        = true;
            } elseif ($clearsFields) {
                $unheld[$mapping['joomla_field_id']] = $pcFieldId;
            }
        }

        if ($values === [] && $unheld === []) {
            return false;
        }

        $memberId = $this->repository->findIdByPcPersonId($pcPersonId);

        if ($memberId === null) {
            $report->recordError($pcPersonId, 'Custom-field write skipped: local member id not found after upsert.');

            return false;
        }

        if ($unheld !== []) {
            $this->unheldFields[$pcPersonId] = ['memberId' => $memberId, 'fields' => $unheld];
        }

        if ($values === []) {
            return false;
        }

        try {
            $written = $this->fieldWriter->writeValues($memberId, $values);
        } catch (\Throwable $e) {
            $report->recordError($pcPersonId, 'Custom-field write failed: ' . $e->getMessage());

            return false;
        }

        $report->customFieldsWritten += $written;

        return $written > 0;
    }

    /**
     * Clear the mapped fields people held nothing for, now the run is over,
     * but only a field someone in the run held a value for. One nobody holds
     * is likelier a field Planning Center stopped returning, such as a tab
     * the token lost access to, than one emptied for everyone, so it keeps
     * its values.
     *
     * @param   SyncReport  $report  Mutated in-place.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function clearUnheldFields(SyncReport $report): void
    {
        if ($this->fieldWriter === null) {
            return;
        }

        foreach ($this->unheldFields as $pcPersonId => $unheld) {
            $clear = [];

            foreach ($unheld['fields'] as $joomlaFieldId => $pcFieldId) {
                if (isset($this->heldFields[$pcFieldId])) {
                    $clear[$joomlaFieldId] = [];
                }
            }

            if ($clear === []) {
                continue;
            }

            try {
                $written = $this->fieldWriter->writeValues($unheld['memberId'], $clear);
            } catch (\Throwable $e) {
                $report->recordError($pcPersonId, 'Custom-field clear failed: ' . $e->getMessage());

                continue;
            }

            $report->customFieldsWritten += $written;

            if ($written > 0) {
                $this->refreshSearchIndex($pcPersonId, $report);
            }
        }
    }

    /**
     * Phase E: per-person avatar cache step. No-op when the engine was
     * constructed without a photo cache (Phase C/D parity).
     *
     * Decision matrix lives in {@see PhotoCacheInterface::cache()}; this
     * method just plumbs the URL + stored hash through and persists the
     * cache's return value. Cache exceptions are captured per-person so
     * a single bad URL doesn't abort the run.
     *
     * @param   int                              $pcPersonId
     * @param   array<string, mixed>             $person
     * @param   SyncReport                       $report
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function cacheAvatar(int $pcPersonId, array $person, SyncReport $report): void
    {
        if ($this->photoCache === null) {
            return;
        }

        $avatarUrl = $this->mapper->extractAvatarUrl($person);

        try {
            $currentHash = $this->repository->findImageHashByPcPersonId($pcPersonId);

            // No photo in Planning Center (none, or its generated initials): forget
            // the one stored before, so a removed photo doesn't linger and a
            // cached initials image isn't shown as a photo.
            if ($avatarUrl === null || AvatarUrl::isPlaceholder($avatarUrl)) {
                if ($currentHash !== null && $currentHash !== '') {
                    $this->repository->updateImageByPcPersonId($pcPersonId, '', '');
                }

                return;
            }

            $result = $this->photoCache->cache($pcPersonId, $avatarUrl, $currentHash);

            if ($result === null) {
                return;
            }

            if ($result->downloaded) {
                $this->repository->updateImageByPcPersonId(
                    $pcPersonId,
                    $result->relativePath,
                    $result->hash,
                );
                $report->photosDownloaded++;
            } else {
                $report->photosUnchanged++;
            }
        } catch (\Throwable $e) {
            $report->recordError($pcPersonId, 'Photo cache failed: ' . $e->getMessage());
            $this->logger->error('PC sync photo cache error.', [
                'pcPersonId' => $pcPersonId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * Phase H: per-person identity-bind step (spec §8.2 trigger #1). No-op
     * when the engine was constructed without a pairing service (Phase
     * C/D/E parity), when the PC person has no email, or when no
     * unblocked Joomla user matches that email.
     *
     * The pair call is a guarded UPDATE — already-paired rows are left
     * alone, so this runs idempotently on every sync without ever
     * overwriting an admin's manual binding.
     *
     * @param   int                   $pcPersonId
     * @param   array<string, mixed>  $attrs   Mapped attrs returned by
     *                                          PersonMapper::map(); read for
     *                                          `email_to`.
     * @param   SyncReport            $report  Mutated in-place.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function tryPairByEmail(int $pcPersonId, array $attrs, SyncReport $report): void
    {
        if ($this->pairing === null) {
            return;
        }

        $email = isset($attrs['email_to']) && \is_string($attrs['email_to']) ? trim($attrs['email_to']) : '';

        if ($email === '') {
            return;
        }

        try {
            $memberId = $this->repository->findIdByPcPersonId($pcPersonId);

            if ($memberId === null) {
                return;
            }

            $userId = $this->pairing->findJoomlaUserIdByEmail($email);

            if ($userId === null) {
                return;
            }

            if ($this->pairing->pairMemberToUser($memberId, $userId)) {
                $report->paired++;
            }
        } catch (\Throwable $e) {
            $report->recordError($pcPersonId, 'Pair-by-email failed: ' . $e->getMessage());
            $this->logger->error('PC sync pair-by-email error.', [
                'pcPersonId' => $pcPersonId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * Tell Smart Search a member changed, so its copy is indexed again (or
     * dropped, for a member hidden from the directory). Failures land in the
     * report: the member itself is already saved.
     *
     * @param   int         $pcPersonId
     * @param   SyncReport  $report      Mutated in-place.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    private function refreshSearchIndex(int $pcPersonId, SyncReport $report): void
    {
        if ($this->searchIndex === null) {
            return;
        }

        try {
            $memberId = $this->repository->findIdByPcPersonId($pcPersonId);

            if ($memberId !== null) {
                $this->searchIndex->memberChanged($memberId);
            }
        } catch (\Throwable $e) {
            $report->recordError($pcPersonId, 'Smart Search update failed: ' . $e->getMessage());
            $this->logger->error('PC sync Smart Search update error.', [
                'pcPersonId' => $pcPersonId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * Issue the first PC `/people/v2/people` GET with filter + includes.
     *
     * @param   list<string>  $membershipStatuses
     *
     * @return  array<string, mixed>
     *
     * @since   2.0.0
     */
    private function fetchFirstPage(array $membershipStatuses): array
    {
        // No server-side where[membership] filter: the household-expansion
        // policy needs every active person in the result set so a member's
        // household-mates (children, spouses) — whose own membership wouldn't
        // qualify — can be pulled in. Membership filtering happens locally in
        // personIncluded(). where[status]=active still drops inactive people
        // (the sweep then hard-deletes any local row that goes inactive).
        return $this->client->getJson('/people/v2/people', [
            'include'       => self::PEOPLE_INCLUDES,
            'per_page'      => '100',
            'where[status]' => 'active',
        ]);
    }

    /**
     * Pull the `links.next` URL from a PC paginated response, or null when
     * there is no next page.
     *
     * @param   array<string, mixed>  $page
     *
     * @return  string|null
     *
     * @since   2.0.0
     */
    private function extractNextLink(array $page): ?string
    {
        $links = $page['links'] ?? null;

        if (!\is_array($links)) {
            return null;
        }

        $next = $links['next'] ?? null;

        return \is_string($next) && $next !== '' ? $next : null;
    }
}
