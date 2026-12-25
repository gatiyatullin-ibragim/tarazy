<?php

declare(strict_types=1);

namespace App\Modules\Groups\Http\Controllers;

use App\Modules\Groups\Models\Group;
use App\Modules\Groups\Services\Groups;
use App\Modules\Identity\Contracts\Directory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Teacher pages for groups. A group the user does not own is a 404 (admins see all). */
final class GroupController
{
    public function __construct(private readonly Groups $groups) {}

    private static function user(Request $request): Authenticatable
    {
        return $request->user() ?? abort(403);
    }

    private function group(Request $request, string $id): Group
    {
        return $this->groups->find(self::user($request), $id) ?? abort(404);
    }

    public function index(Request $request): Response
    {
        return Inertia::render('teach/groups/index', ['groups' => $this->groups->usableBy(self::user($request))]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $g = $this->groups->create(self::user($request), $data['name'], $request->ip());

        return redirect()->route('teach.groups.show', $g->public_id)->with('status', 'groups.created');
    }

    public function show(Request $request, string $group, Directory $directory): Response
    {
        $g = $this->group($request, $group);
        $people = $directory->people($g->memberIds());
        uasort($people, fn (array $a, array $b): int => [$a['name'], $a['email']] <=> [$b['name'], $b['email']]);
        $members = [];
        foreach ($people as $id => $p) {
            // The member id is internal: the page posts it back only to remove that member from this group.
            $members[] = ['key' => $id, 'name' => $p['name'], 'email' => $p['email']];
        }

        return Inertia::render('teach/groups/show', [
            'group' => ['id' => $g->public_id, 'name' => $g->name],
            'members' => $members,
        ]);
    }

    public function update(Request $request, string $group): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $this->groups->rename(self::user($request), $this->group($request, $group), $data['name'], $request->ip());

        return back()->with('status', 'groups.saved');
    }

    public function addMembers(Request $request, string $group): RedirectResponse
    {
        $data = $request->validate(['emails' => ['required', 'string', 'max:100000']]);
        $emails = preg_split('/[\s,;]+/u', $data['emails'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($emails) > Groups::MAX_MEMBERS) {
            return back()->with('problems', ['groups.too_many']);
        }
        $r = $this->groups->addMembers(self::user($request), $this->group($request, $group), $emails, $request->ip());
        if ($r['full']) {
            return back()->with('problems', ['groups.too_many']);
        }
        $back = back()->with('status', 'groups.members_added');

        // Addresses are shown back as typed: they are the teacher's own input, not someone's data.
        return $r['unknown'] === [] ? $back : $back->with('problems', ['groups.unknown_emails', ...array_slice($r['unknown'], 0, 50)]);
    }

    public function removeMember(Request $request, string $group, int $member): RedirectResponse
    {
        $this->groups->removeMember(self::user($request), $this->group($request, $group), $member, $request->ip());

        return back()->with('status', 'groups.saved');
    }

    public function destroy(Request $request, string $group): RedirectResponse
    {
        $this->groups->delete(self::user($request), $this->group($request, $group), $request->ip());

        return redirect()->route('teach.groups.index')->with('status', 'groups.deleted');
    }
}
