<?php

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Tests\Service\Pc;

use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\HouseholdRepositoryInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\MemberRepositoryInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PersonMapper;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\SyncEngine;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\UpsertOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The households a run leaves with nobody in them are deleted, but only
 * after a walk that reached the end of Planning Center's list and saw
 * someone. A member Planning Center puts in no household leaves the one
 * they were in.
 */
#[CoversClass(SyncEngine::class)]
#[CoversClass(PersonMapper::class)]
final class SyncEngineHouseholdsTest extends TestCase
{
    #[Test]
    public function aCompleteWalkDeletesTheHouseholdsItLeftEmpty(): void
    {
        $households = $this->households(removes: 2);
        $report     = $this->engine($this->client([$this->person(1)]), $this->members(), $households)->run([]);

        self::assertSame(1, $households->sweeps);
        self::assertSame(2, $report->householdsRemoved);
        self::assertSame(2, $report->toArray()['householdsRemoved']);
        self::assertSame([], $report->errors);
    }

    #[Test]
    public function aWalkStoppedAtThePageCapDeletesNoHousehold(): void
    {
        $households = $this->households(removes: 2);
        $report     = $this->engine($this->client([$this->person(1)], endless: true), $this->members(), $households)->run([]);

        self::assertSame(0, $households->sweeps, 'The people a capped run did not reach may still be in them.');
        self::assertSame(0, $report->householdsRemoved);
    }

    #[Test]
    public function aRunThatSeesNobodyDeletesNoHousehold(): void
    {
        $households = $this->households(removes: 2);
        $this->engine($this->client([]), $this->members(), $households)->run([]);

        self::assertSame(0, $households->sweeps);
    }

    #[Test]
    public function aFailedHouseholdSweepIsReportedAndTheRunFinishes(): void
    {
        $households = $this->households(fails: true);
        $report     = $this->engine($this->client([$this->person(1)]), $this->members(), $households)->run([]);

        self::assertSame(1, $report->added);
        self::assertCount(1, $report->errors);
        self::assertStringContainsString('Household sweep failed', $report->errors[0]['message']);
    }

    #[Test]
    public function aMemberInNoHouseholdLeavesTheOneTheyWereIn(): void
    {
        $members = $this->members();
        $people  = [
            $this->person(1, ['households' => ['data' => []]]),
            $this->person(2),
            $this->person(3, ['households' => ['data' => null]]),
            $this->person(4, ['households' => ['data' => [['type' => 'Household', 'id' => '55']]]]),
        ];
        $included = [['type' => 'Household', 'id' => '55', 'attributes' => ['name' => 'Fourth household']]];

        $this->engine($this->client($people, $included), $members, $this->households())->run([]);

        self::assertSame(0, $members->funitid[1], 'Planning Center lists no household for them.');
        self::assertArrayNotHasKey(2, $members->funitid, 'Without the relationship, their household is left as it was.');
        self::assertArrayNotHasKey(3, $members->funitid, 'Nor when it came without its data.');
        self::assertSame(77, $members->funitid[4], 'A household they belong to is linked.');
    }

    private function engine(Client $client, MemberRepositoryInterface $members, HouseholdRepositoryInterface $households): SyncEngine
    {
        return new SyncEngine(client: $client, repository: $members, mapper: new PersonMapper(), households: $households);
    }

    /**
     * A Person, with the relationships given.
     *
     * @param   array<string, mixed>  $relationships
     *
     * @return  array<string, mixed>
     */
    private function person(int $id, array $relationships = []): array
    {
        return [
            'type'          => 'Person',
            'id'            => (string) $id,
            'attributes'    => ['first_name' => 'Person', 'last_name' => (string) $id],
            'relationships' => $relationships,
        ];
    }

    /**
     * One page of the people given, or the same page without end.
     *
     * @param   list<array<string, mixed>>  $people
     * @param   list<array<string, mixed>>  $included
     */
    private function client(array $people, array $included = [], bool $endless = false): Client
    {
        return new class ($people, $included, $endless) extends Client {
            public function __construct(private array $people, private array $included, private bool $endless)
            {
                // bypass parent
            }

            public function getJson(string $path, array $query = []): array
            {
                return $this->page();
            }

            public function getJsonAbsolute(string $url): array
            {
                return $this->page();
            }

            /** @return array<string, mixed> */
            private function page(): array
            {
                return [
                    'data'     => $this->people,
                    'included' => $this->included,
                    'links'    => $this->endless ? ['next' => 'https://api.example.test/people?offset=1'] : [],
                ];
            }
        };
    }

    private function members(): MemberRepositoryInterface
    {
        return new class implements MemberRepositoryInterface {
            /** @var array<int, int> Each person's household, as the run set it. */
            public array $funitid = [];

            public function upsertByPcPersonId(array $attrs): UpsertOutcome
            {
                if (\array_key_exists('funitid', $attrs)) {
                    $this->funitid[(int) $attrs['pc_person_id']] = $attrs['funitid'];
                }

                return UpsertOutcome::Added;
            }

            public function deleteMissingPcPersonIds(array $seenPcPersonIds): int
            {
                return 0;
            }

            public function findIdByPcPersonId(int $pcPersonId): ?int
            {
                return 1000 + $pcPersonId;
            }

            public function updateImageByPcPersonId(int $pcPersonId, string $relativePath, string $hash): void {}

            public function findImageHashByPcPersonId(int $pcPersonId): ?string
            {
                return null;
            }
        };
    }

    private function households(int $removes = 0, bool $fails = false): HouseholdRepositoryInterface
    {
        return new class ($removes, $fails) implements HouseholdRepositoryInterface {
            public int $sweeps = 0;

            public function __construct(private int $removes, private bool $fails) {}

            public function upsertByPcHouseholdId(array $fields): int
            {
                return 77;
            }

            public function findImageHashByPcHouseholdId(int $pcHouseholdId): ?string
            {
                return null;
            }

            public function updateImageByPcHouseholdId(int $pcHouseholdId, string $relativePath, string $hash): void {}

            public function deleteEmpty(): int
            {
                $this->sweeps++;

                if ($this->fails) {
                    throw new \RuntimeException('database went away');
                }

                return $this->removes;
            }
        };
    }
}
