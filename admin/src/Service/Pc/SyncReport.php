<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Outcome of a single sync run.
 *
 * Populated by {@see SyncEngine::run()} and emitted to action logs / returned
 * to the Cpanel UI as JSON. Per-row errors are captured (one entry per
 * offending PC person id) so a single bad payload doesn't abort the run —
 * see spec §5.5.
 *
 * @since  2.0.0
 */
final class SyncReport
{
    /**
     * Total PC people seen across all paginated responses, including ones
     * that subsequently errored.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $seen = 0;

    /**
     * Local rows newly inserted this run.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $added = 0;

    /**
     * Local rows updated in place this run.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $updated = 0;

    /**
     * Local PC-synced rows hard-deleted by the sweep step — people who went
     * inactive in PC or left the org and so were not seen this run.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $deleted = 0;

    /**
     * Rows previously archived that came back in this run's PC result and
     * were re-enabled. Tracked separately so the run summary surfaces
     * "people who returned."
     *
     * @var    int
     * @since  2.0.0
     */
    public int $unarchived = 0;

    /**
     * People this run skipped because they were removed under a privacy
     * request: nothing from Planning Center was written for them.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $suppressed = 0;

    /**
     * People released from a privacy removal whom this run refilled and
     * listed again.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $restored = 0;

    /**
     * Phase D: how many custom fields changed this run, counting each
     * member's separately: given new values, or cleared. A field already
     * holding what Planning Center does isn't counted.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $customFieldsWritten = 0;

    /**
     * Phase E: avatars actually downloaded this run (URL hash differed
     * from the stored value, or no hash was stored yet).
     *
     * @var    int
     * @since  2.0.0
     */
    public int $photosDownloaded = 0;

    /**
     * Phase E: avatars whose URL hash matched the stored value, so the
     * existing cache file was kept. Tracked separately so the run
     * summary distinguishes "we saved bandwidth" from "we wrote bytes."
     *
     * @var    int
     * @since  2.0.0
     */
    public int $photosUnchanged = 0;

    /**
     * Phase H: member rows newly paired to a Joomla user this run via the
     * email-match heuristic (spec §8.2 trigger #1). Members already paired,
     * unmatched emails, and ambiguous matches do NOT increment this — only
     * successful state changes from unpaired → paired count.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $paired = 0;

    /**
     * Member rows linked to a household (family unit) this run. Counts each
     * person whose `funitid` was resolved from a PC household — not the number
     * of distinct households.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $householdsLinked = 0;

    /**
     * Planning Center households deleted this run because no member belongs
     * to them any more, with their cached family photos.
     *
     * @var    int
     * @since  2.0.0
     */
    public int $householdsRemoved = 0;

    /**
     * Per-person error list, one entry per failure.
     *
     * @var    list<array{pcPersonId: int|null, message: string}>
     * @since  2.0.0
     */
    public array $errors = [];

    /**
     * @var    \DateTimeImmutable
     * @since  2.0.0
     */
    public \DateTimeImmutable $startedAt;

    /**
     * @var    \DateTimeImmutable|null
     * @since  2.0.0
     */
    public ?\DateTimeImmutable $finishedAt = null;

    /**
     * Constructor.
     *
     * @param   \DateTimeImmutable|null  $startedAt  Start timestamp. Defaults to "now"
     *                                               so production callers don't need
     *                                               to wire a clock.
     *
     * @since   2.0.0
     */
    public function __construct(?\DateTimeImmutable $startedAt = null)
    {
        $this->startedAt = $startedAt ?? new \DateTimeImmutable();
    }

    /**
     * Append one error entry. Does not throw — the report is meant to
     * survive partial failures.
     *
     * @param   int|null  $pcPersonId  PC person id, or null if the error is
     *                                  pre-row (e.g. malformed page envelope).
     * @param   string    $message     Human-readable error message.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    public function recordError(?int $pcPersonId, string $message): void
    {
        $this->errors[] = ['pcPersonId' => $pcPersonId, 'message' => $message];
    }

    /**
     * Mark the run as finished — stamps the finishedAt timestamp.
     *
     * @return  void
     *
     * @since   2.0.0
     */
    public function finish(): void
    {
        $this->finishedAt = new \DateTimeImmutable();
    }

    /**
     * Count of recorded errors.
     *
     * @return  int
     *
     * @since   2.0.0
     */
    public function errorCount(): int
    {
        return \count($this->errors);
    }

    /**
     * Whether the run completed with zero errors.
     *
     * @return  bool
     *
     * @since   2.0.0
     */
    public function success(): bool
    {
        return $this->errors === [];
    }

    /**
     * Elapsed seconds between start and finish, or null if {@see finish()}
     * was never called.
     *
     * @return  float|null
     *
     * @since   2.0.0
     */
    public function durationSeconds(): ?float
    {
        if ($this->finishedAt === null) {
            return null;
        }

        return (float) ($this->finishedAt->format('U.u')) - (float) ($this->startedAt->format('U.u'));
    }

    /**
     * Serialise to a JSON-friendly array. Used by the Cpanel sync endpoint
     * to render results in the admin UI.
     *
     * @return  array<string, mixed>
     *
     * @since   2.0.0
     */
    public function toArray(): array
    {
        return [
            'seen'             => $this->seen,
            'added'            => $this->added,
            'updated'          => $this->updated,
            'deleted'          => $this->deleted,
            'unarchived'       => $this->unarchived,
            'suppressed'       => $this->suppressed,
            'restored'         => $this->restored,
            'customFieldsWritten' => $this->customFieldsWritten,
            'photosDownloaded'    => $this->photosDownloaded,
            'photosUnchanged'     => $this->photosUnchanged,
            'paired'              => $this->paired,
            'householdsLinked'    => $this->householdsLinked,
            'householdsRemoved'   => $this->householdsRemoved,
            'errorCount'       => $this->errorCount(),
            'errors'           => $this->errors,
            'startedAt'        => $this->startedAt->format(\DateTimeImmutable::ATOM),
            'finishedAt'       => $this->finishedAt?->format(\DateTimeImmutable::ATOM),
            'durationSeconds'  => $this->durationSeconds(),
            'success'          => $this->success(),
        ];
    }
}
