<?php

namespace Tests\Feature;

use App\Models\Worker;
use App\Models\WorkerJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkerApiTest extends TestCase
{
    use RefreshDatabase;

    private function worker(string $name = 'ai-pc'): array
    {
        return Worker::register($name);
    }

    private function as(string $token): static
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Worker-Version' => '0.4.0']);
    }

    public function test_requests_without_a_valid_token_are_rejected(): void
    {
        $this->postJson('/api/worker/v1/heartbeat')->assertUnauthorized();
        $this->as('ow_wrong')->postJson('/api/worker/v1/heartbeat')->assertUnauthorized();
    }

    public function test_disabled_worker_is_rejected(): void
    {
        [$worker, $token] = $this->worker();
        $worker->update(['enabled' => false]);

        $this->as($token)->postJson('/api/worker/v1/heartbeat')->assertUnauthorized();
    }

    public function test_only_the_token_hash_is_stored(): void
    {
        [$worker, $token] = $this->worker();

        $this->assertNotSame($token, $worker->fresh()->token_hash);
        $this->assertSame(hash('sha256', $token), $worker->fresh()->token_hash);
    }

    public function test_new_token_replaces_the_old_one(): void
    {
        [$worker, $old] = $this->worker();

        $this->artisan('worker:create', ['name' => 'ai-pc'])->assertFailed();
        $this->artisan('worker:create', ['name' => 'ai-pc', '--new-token' => true])->assertSuccessful();

        $this->assertSame(1, Worker::count());
        $this->as($old)->postJson('/api/worker/v1/heartbeat')->assertUnauthorized();
        $this->assertNotSame(hash('sha256', $old), $worker->fresh()->token_hash);
    }

    public function test_heartbeat_records_status_and_version(): void
    {
        [$worker, $token] = $this->worker();

        $this->as($token)->postJson('/api/worker/v1/heartbeat', ['status' => ['comsec' => 'logged_in']])
            ->assertOk()->assertJson(['protocol' => 1]);

        $worker->refresh();
        $this->assertSame('0.4.0', $worker->version);
        $this->assertSame(['comsec' => 'logged_in'], $worker->last_status);
        $this->assertNotNull($worker->last_seen_at);
    }

    public function test_claim_returns_nothing_when_queue_is_empty(): void
    {
        [, $token] = $this->worker();

        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])->assertNoContent();
    }

    public function test_claim_hands_out_the_oldest_job_under_a_lease(): void
    {
        [$worker, $token] = $this->worker();
        $first = WorkerJob::enqueue('comsec.lookup', ['company' => '123456-X']);
        WorkerJob::enqueue('comsec.lookup', ['company' => '234567-A']);

        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])
            ->assertOk()
            ->assertJsonPath('job.id', $first->uuid)
            ->assertJsonPath('job.payload.company', '123456-X')
            ->assertJsonPath('job.attempt', 1);

        $first->refresh();
        $this->assertSame(WorkerJob::CLAIMED, $first->status);
        $this->assertSame($worker->id, $first->worker_id);
        $this->assertTrue($first->lease_expires_at->isFuture());
    }

    public function test_a_claim_releases_a_job_the_worker_abandoned(): void
    {
        // The worker asks for a job only when idle, so a lease it still holds when it asks
        // again belongs to a job it abandoned (restarted mid-job): released at once.
        [, $token] = $this->worker();
        $a = WorkerJob::enqueue('comsec.lookup', ['company' => 'A']);
        WorkerJob::enqueue('comsec.lookup', ['company' => 'B']);

        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])
            ->assertOk()->assertJsonPath('job.id', $a->uuid)->assertJsonPath('job.attempt', 1);
        // Restarted: A goes back to the queue and, being the oldest, is handed out again.
        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])
            ->assertOk()->assertJsonPath('job.id', $a->uuid)->assertJsonPath('job.attempt', 2);
        // Restarted again: A has no attempts left and fails; B is next.
        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])
            ->assertOk()->assertJsonPath('job.attempt', 1);
        $this->assertSame(WorkerJob::FAILED, $a->fresh()->status);
        $this->assertSame('the worker was restarted while running it', $a->fresh()->error['reason']);
    }

    public function test_a_claimed_job_is_not_given_to_another_worker(): void
    {
        [, $tokenA] = $this->worker('a');
        [, $tokenB] = $this->worker('b');
        WorkerJob::enqueue('comsec.lookup', ['company' => 'A']);

        $this->as($tokenA)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])->assertOk();
        $this->as($tokenB)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])->assertNoContent();
    }

    public function test_claim_only_returns_requested_types(): void
    {
        [, $token] = $this->worker();
        WorkerJob::enqueue('comsec.lookup', ['company' => 'A']);

        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['portal.check']])->assertNoContent();
    }

    public function test_result_completes_the_job(): void
    {
        [, $token] = $this->worker();
        $job = WorkerJob::enqueue('comsec.lookup', ['company' => 'A']);
        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']]);

        $this->as($token)->postJson("/api/worker/v1/jobs/{$job->uuid}/result", [
            'ok' => true,
            'result' => ['company' => ['name' => 'TEST SDN. BHD.']],
        ])->assertOk()->assertJson(['status' => 'succeeded']);

        $job->refresh();
        $this->assertSame(WorkerJob::SUCCEEDED, $job->status);
        $this->assertSame('TEST SDN. BHD.', $job->result['company']['name']);
        $this->assertNotNull($job->finished_at);
    }

    public function test_failure_result_keeps_the_structured_error(): void
    {
        [, $token] = $this->worker();
        $job = WorkerJob::enqueue('comsec.lookup', ['company' => 'east']);
        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']]);

        $this->as($token)->postJson("/api/worker/v1/jobs/{$job->uuid}/result", [
            'ok' => false,
            'error' => ['kind' => 'ambiguous', 'candidates' => [['Company Name' => 'A'], ['Company Name' => 'B']]],
        ])->assertOk()->assertJson(['status' => 'failed']);

        $this->assertSame('ambiguous', $job->fresh()->error['kind']);
    }

    public function test_only_the_lease_holder_can_report(): void
    {
        [, $tokenA] = $this->worker('a');
        [, $tokenB] = $this->worker('b');
        $job = WorkerJob::enqueue('comsec.lookup', ['company' => 'A']);
        $this->as($tokenA)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']]);

        $this->as($tokenB)->postJson("/api/worker/v1/jobs/{$job->uuid}/result", ['ok' => true, 'result' => []])
            ->assertStatus(409);
        $this->assertSame(WorkerJob::CLAIMED, $job->fresh()->status);
    }

    public function test_progress_extends_the_lease(): void
    {
        [, $token] = $this->worker();
        $job = WorkerJob::enqueue('comsec.lookup', ['company' => 'A']);
        $this->as($token)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']]);
        $this->travel(4)->minutes();

        $this->as($token)->postJson("/api/worker/v1/jobs/{$job->uuid}/progress", ['step' => 'directors'])->assertOk();

        $this->travel(4)->minutes();
        $this->assertTrue($job->fresh()->isLeasedTo(Worker::first()));
    }

    public function test_expired_lease_requeues_then_fails_after_max_attempts(): void
    {
        [, $tokenA] = $this->worker('a');
        [, $tokenB] = $this->worker('b');
        $job = WorkerJob::enqueue('comsec.lookup', ['company' => 'A']);

        $this->as($tokenA)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])->assertOk();
        $this->travel(WorkerJob::LEASE_SECONDS + 1)->seconds();

        // The lease ran out: worker B gets the job as attempt 2.
        $this->as($tokenB)->postJson('/api/worker/v1/claim', ['types' => ['comsec.lookup']])
            ->assertOk()->assertJsonPath('job.attempt', 2);

        // Worker A's late result is refused.
        $this->as($tokenA)->postJson("/api/worker/v1/jobs/{$job->uuid}/result", ['ok' => true, 'result' => []])
            ->assertStatus(409);

        // Attempt 2 also expires: the job fails instead of running a third time.
        $this->travel(WorkerJob::LEASE_SECONDS + 1)->seconds();
        WorkerJob::expireLeases();
        $job->refresh();
        $this->assertSame(WorkerJob::FAILED, $job->status);
        $this->assertSame('lease_expired', $job->error['kind']);
    }

    public function test_lookup_command_queues_a_job(): void
    {
        $this->artisan('comsec:lookup', ['company' => '123456-X'])->assertSuccessful();

        $job = WorkerJob::first();
        $this->assertSame('comsec.lookup', $job->type);
        $this->assertSame(['company' => '123456-X', 'details' => true], $job->payload);
    }
}
