<?php

namespace App\Livewire;

use App\Models\Team;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;

class NavbarDeleteTeam extends Component
{
    use AuthorizesRequests;

    public $team;

    #[Locked]
    public ?int $teamId = null;

    public function mount()
    {
        $currentTeam = currentTeam();
        $this->team = $currentTeam->name;
        $this->teamId = $currentTeam->id;
    }

    public function delete($password)
    {
        $currentTeam = Team::findOrFail(currentTeam()->id);

        // The session's current team may have been switched since this component was rendered.
        if ($this->teamId === null || $currentTeam->id !== $this->teamId) {
            abort(403);
        }

        $this->authorize('delete', $currentTeam);

        if ($currentTeam->id === 0
            || $currentTeam->personal_team
            || Auth::user()->teams()->count() <= 1
            || $currentTeam->subscription
            || ! $currentTeam->isEmpty()) {
            abort(403, 'This team cannot be deleted from here. Use the team settings page.');
        }

        if (! verifyPasswordConfirmation($password, $this)) {
            return;
        }

        $currentTeam->delete();

        $currentTeam->members->each(function ($user) use ($currentTeam) {
            if ($user->id === Auth::id()) {
                return;
            }
            $user->teams()->detach($currentTeam);
            $session = DB::table('sessions')->where('user_id', $user->id)->first();
            if ($session) {
                DB::table('sessions')->where('id', $session->id)->delete();
            }
        });

        refreshSession();

        return redirectRoute($this, 'team.index');
    }

    public function render()
    {
        return view('livewire.navbar-delete-team');
    }
}
