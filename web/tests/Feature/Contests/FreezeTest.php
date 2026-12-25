<?php

declare(strict_types=1);

use App\Modules\Contests\Services\ContestAdmin;
use App\Modules\Contests\Services\ContestRefused;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Scoreboard\Services\Cells;
use App\Modules\Scoreboard\Services\Live;
use App\Modules\Submissions\Services\ResultApplier;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Brief §7: "Во время заморозки скрытые результаты не попадают в API, WebSocket и HTML."
 * Alice solves A after the freeze. Bob (participant) must not learn it from the page props, the HTML, the JSON
 * API or a broadcast. The jury sees it; Alice sees her own result; after unfreezing everyone sees it.
 */
beforeEach(function (): void {
    flushStreams();
    Carbon::setTestNow('2026-12-25 10:00:00');
    $this->owner = userWith(Role::Teacher);
    $this->alice = userWith();
    $this->bob = userWith();
    $this->contest = contestWith($this->owner, [judgeableProblem(3, 'fa'), judgeableProblem(3, 'fb')], [$this->alice, $this->bob], 'icpc', -60);
    // Before the freeze Bob solves B; visible to all.
    $s = contestSubmit($this->bob, $this->contest, 'B');
    app(ResultApplier::class)->apply(judgeResult($s->public_id, 1, 'OK'));
    Carbon::setTestNow('2026-12-25 10:10:00');
    app(ContestAdmin::class)->freezeNow($this->owner, $this->contest, null);
    Carbon::setTestNow('2026-12-25 10:20:00');
    $this->secret = contestSubmit($this->alice, $this->contest->refresh(), 'A');
    // Every broadcast is recorded to check what leaves through the WebSocket.
    $this->sent = new ArrayObject;
    $sent = $this->sent;
    $fake = Mockery::mock(Broadcaster::class);
    $fake->shouldReceive('broadcast')->andReturnUsing(function (array $channels, string $event, array $payload) use ($sent): void {
        $sent[] = [$channels, $event, $payload];
    });
    $manager = Mockery::mock(BroadcastManager::class);
    $manager->shouldReceive('connection')->andReturn($fake);
    $this->app->instance(BroadcastManager::class, $manager);
    $this->app->forgetInstance(Live::class);
    $this->app->forgetInstance(Cells::class);
    app(ResultApplier::class)->apply(judgeResult($this->secret->public_id, 1, 'OK'));
});

afterEach(fn () => Carbon::setTestNow());

function aliceCellA(array $board): array
{
    foreach ($board['rows'] as $row) {
        if (($row['name'] ?? null) === test()->alice->name) {
            return $row['cells']['A'] ?? [];
        }
    }

    return [];
}

it('keeps the frozen result out of the participant\'s JSON, page and HTML', function (): void {
    $json = $this->actingAs($this->bob)->getJson("/api/v1/contests/{$this->contest->public_id}/scoreboard")->assertOk()->json();
    expect($json['audience'])->toBe('public')
        ->and($json['contest']['frozen'])->toBeTrue()
        ->and(aliceCellA($json))->toMatchArray(['solved' => false, 'pending' => 1])
        ->and($json['me']['cells']['A'] ?? null)->toBeNull();
    // Bob is first in the public standings (he solved B before the freeze), Alice has nothing visible.
    expect($json['rows'][0]['name'])->toBe($this->bob->name)->and($json['rows'][1]['solved'])->toBe(0);

    $this->actingAs($this->bob)->get("/contests/{$this->contest->public_id}/scoreboard")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('board.audience', 'public')->where('board.rows.1.solved', 0)->where('board.rows.1.cells.A.solved', false));
    // The initial page props are embedded in the HTML; decode them as the browser would.
    $html = (string) $this->actingAs($this->bob)->get("/contests/{$this->contest->public_id}/scoreboard")->getContent();
    $embedded = preg_match('#<script data-page="app" type="application/json"[^>]*>(.*?)</script>#s', $html, $m) === 1 ? $m[1]
        : (preg_match('/data-page="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '');
    $page = json_decode($embedded, true, flags: JSON_THROW_ON_ERROR);
    expect(aliceCellA($page['props']['board']))->toMatchArray(['solved' => false, 'pending' => 1])
        ->and($html)->not->toContain($this->secret->public_id);
});

it('sends no hidden result through the WebSocket', function (): void {
    $public = array_values(array_filter((array) $this->sent->getArrayCopy(), fn ($b) => str_starts_with((string) $b[0][0], 'private-contests.') && str_ends_with((string) $b[0][0], '.public')));
    $jury = array_values(array_filter((array) $this->sent->getArrayCopy(), fn ($b) => str_starts_with((string) $b[0][0], 'private-contests.') && str_ends_with((string) $b[0][0], '.jury')));
    expect($jury)->not->toBeEmpty();
    foreach ([...$public, ...$jury] as [, , $payload]) {
        // Events carry only "reload": no verdicts, names or cells.
        expect(array_keys($payload))->toBeIn([['v'], ['h']])->and(json_encode($payload))->not->toContain('OK');
    }
    // Alice's judged submission did not change the public projection, so the public channel heard nothing.
    expect($public)->toBeEmpty();
});

it('shows the jury everything and the participant their own result', function (): void {
    $jury = $this->actingAs($this->owner)->getJson("/api/v1/contests/{$this->contest->public_id}/scoreboard")->json();
    expect($jury['audience'])->toBe('jury')->and(aliceCellA($jury))->toMatchArray(['solved' => true]);

    $alice = $this->actingAs($this->alice)->getJson("/api/v1/contests/{$this->contest->public_id}/scoreboard")->json();
    expect($alice['me']['cells']['A'])->toMatchArray(['solved' => true])
        ->and(aliceCellA($alice))->toMatchArray(['solved' => false, 'pending' => 1]);
});

it('reveals everything after unfreezing, which is possible only after the end', function (): void {
    $admin = app(ContestAdmin::class);
    expect(fn () => $admin->unfreeze($this->owner, $this->contest->refresh(), null))->toThrow(ContestRefused::class);
    Carbon::setTestNow($this->contest->ends_at->addMinute());
    $admin->unfreeze($this->owner, $this->contest->refresh(), null);
    $json = $this->actingAs($this->bob)->getJson("/api/v1/contests/{$this->contest->public_id}/scoreboard")->json();
    expect($json['contest']['frozen'])->toBeFalse()->and(aliceCellA($json))->toMatchArray(['solved' => true, 'pending' => 0]);
    // Positive control for the silence above: when the public projection does change, the public channel is told.
    $public = array_filter((array) $this->sent->getArrayCopy(), fn ($b) => (string) $b[0][0] === "private-contests.{$this->contest->public_id}.public");
    expect($public)->toHaveCount(1)->and(array_keys(array_values($public)[0][2]))->toBe(['h']);
});
