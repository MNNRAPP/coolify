<?php

namespace App\Policies;

use App\Models\Service;
use App\Models\User;

class ServicePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Service $service): bool
    {
        return true;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        // API requests act on the token's team, which can differ from the session team.
        $teamId = data_get($user->currentAccessToken(), 'team_id') ?? currentTeam()?->id;
        if (is_null($teamId)) {
            return false;
        }

        return $user->isAdminOfTeam((int) $teamId);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Service $service): bool
    {
        return $this->isAdminOfServiceTeam($user, $service);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Service $service): bool
    {
        return $this->isAdminOfServiceTeam($user, $service);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Service $service): bool
    {
        return $this->isAdminOfServiceTeam($user, $service);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Service $service): bool
    {
        return $this->isAdminOfServiceTeam($user, $service);
    }

    public function stop(User $user, Service $service): bool
    {
        return $this->isMemberOfServiceTeam($user, $service);
    }

    /**
     * Determine whether the user can manage environment variables.
     */
    public function manageEnvironment(User $user, Service $service): bool
    {
        return $this->isAdminOfServiceTeam($user, $service);
    }

    /**
     * Determine whether the user can deploy the service.
     */
    public function deploy(User $user, Service $service): bool
    {
        return $this->isMemberOfServiceTeam($user, $service);
    }

    public function accessTerminal(User $user, Service $service): bool
    {
        return $this->isMemberOfServiceTeam($user, $service);
    }

    private function isAdminOfServiceTeam(User $user, Service $service): bool
    {
        $team = $service->team();
        if (! $team) {
            return false;
        }

        return $user->isAdminOfTeam($team->id);
    }

    private function isMemberOfServiceTeam(User $user, Service $service): bool
    {
        $team = $service->team();
        if (! $team) {
            return false;
        }

        return $user->teams->contains('id', $team->id);
    }
}
