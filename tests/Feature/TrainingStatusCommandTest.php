<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** training:update-status used to crash every night (wrong model), so trainings never left 'Scheduled'. */
class TrainingStatusCommandTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    public function test_trainings_move_to_ongoing_and_completed_including_missed_days()
    {
        $this->buildDemoOrganisation();
        $program = DB::table('learning_programs')->where('resort_id', $this->resortId)->value('id')
            ?? DB::table('learning_programs')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Status test', 'created_at' => now(), 'updated_at' => now()]);
        $make = fn ($start, $end, $status = 'Scheduled') => DB::table('training_schedules')->insertGetId([
            'resort_id' => $this->resortId, 'training_id' => $program, 'start_date' => $start, 'end_date' => $end,
            'start_time' => '09:00', 'end_time' => '10:00', 'venue' => 'Hall', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $ended = $make(now()->subDays(20)->toDateString(), now()->subDays(18)->toDateString());          // missed many nights
        $running = $make(now()->subDay()->toDateString(), now()->addDay()->toDateString());
        $lastDay = $make(now()->subDay()->toDateString(), now()->toDateString(), 'Ongoing');            // still running today
        $future = $make(now()->addDays(3)->toDateString(), now()->addDays(4)->toDateString());
        $pending = $make(now()->subDays(5)->toDateString(), now()->subDays(4)->toDateString(), 'Pending');

        $this->artisan('training:update-status')->assertExitCode(0);

        $status = fn ($id) => DB::table('training_schedules')->where('id', $id)->value('status');
        $this->assertSame('Completed', $status($ended));
        $this->assertSame('Ongoing', $status($running));
        $this->assertSame('Ongoing', $status($lastDay));
        $this->assertSame('Scheduled', $status($future));
        $this->assertSame('Pending', $status($pending), 'not-yet-approved trainings are left alone');
    }
}
