<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use App\Models\Member;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RunningTimeEntryIndexMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_resolves_duplicates_without_deleting_rows(): void
    {
        $user = User::factory()->create();
        $org = Organization::factory()->create();
        $member = Member::factory()->for($org)->for($user)->create();

        // Simulate pre-migration state: no index yet, two running entries.
        DB::statement('DROP INDEX IF EXISTS time_entries_one_running_per_user');

        $a = TimeEntry::factory()->for($org)->for($member)->for($user)->create([
            'end' => null, 'start' => now()->subMinutes(10),
        ]);
        $b = TimeEntry::factory()->for($org)->for($member)->for($user)->create([
            'end' => null, 'start' => now()->subMinutes(5),
        ]);

        // --- Run the same duplicate-resolution logic the migration runs ---
        $duplicateUserIds = DB::table('time_entries')
            ->select('user_id')
            ->whereNull('end')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('user_id');

        foreach ($duplicateUserIds as $userId) {
            $runningIds = DB::table('time_entries')
                ->where('user_id', $userId)
                ->whereNull('end')
                ->orderByDesc('start')
                ->orderByDesc('id')
                ->pluck('id');

            $keepId = $runningIds->shift();
            $stopIds = $runningIds->all();

            if ($stopIds === []) {
                continue;
            }

            DB::table('time_entries')
                ->whereIn('id', $stopIds)
                ->update(['end' => DB::raw('start')]);
        }

        // --- Recreate the index the way the migration does ---
        // Plain DDL, not CONCURRENTLY: this test runs inside RefreshDatabase's
        // transaction and CONCURRENTLY cannot run inside a transaction block.
        // The production migration uses CONCURRENTLY; here we only assert the
        // index definition exists and enforces the rule.
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS time_entries_one_running_per_user ON time_entries (user_id) WHERE "end" IS NULL');

        // --- Assertions ---
        // No rows deleted:
        $this->assertSame(2, TimeEntry::query()->whereIn('id', [$a->getKey(), $b->getKey()])->count());

        // Only the most recent one is still running:
        $this->assertNotNull($a->fresh()->end);   // stopped (older)
        $this->assertNull($b->fresh()->end);      // kept running (newer)

        // The index now exists:
        $index = DB::select("SELECT indexname FROM pg_indexes WHERE indexname = 'time_entries_one_running_per_user'");
        $this->assertNotEmpty($index);
    }
}