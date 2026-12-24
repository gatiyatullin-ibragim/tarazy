<?php

declare(strict_types=1);

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function oneEntry(?int $actorId = null): int
{
    app(AuditLog::class)->record(new AuditEntry($actorId, $actorId ? 'user' : 'system', 'test.action', 'thing', 'T1', ['k' => 1]));

    return (int) DB::table('audit_log')->max('id');
}

it('refuses to update an entry', function () {
    $id = oneEntry();
    expect(fn () => DB::table('audit_log')->where('id', $id)->update(['action' => 'forged']))->toThrow(QueryException::class);
});

it('refuses to delete an entry', function () {
    $id = oneEntry();
    expect(fn () => DB::table('audit_log')->where('id', $id)->delete())->toThrow(QueryException::class);
});

it('refuses to truncate the log', function () {
    oneEntry();
    expect(fn () => DB::statement('TRUNCATE audit_log'))->toThrow(QueryException::class);
});

it('keeps the entry but forgets the actor when an account is erased', function () {
    $user = userWith();
    $id = oneEntry($user->id);
    $user->delete();
    $row = DB::table('audit_log')->where('id', $id)->sole();
    expect($row->actor_id)->toBeNull()->and($row->action)->toBe('test.action');
});
