<?php

namespace App\Policies;

use App\Models\Application;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ApplicationPolicy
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
    public function view(User $user, Application $application): bool
    {
        return true;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Application $application): Response
    {
        if ($this->isAdminOfApplicationTeam($user, $application)) {
            return Response::allow();
        }

        return Response::deny('As a member, you cannot update this application.<br/><br/>You need at least admin or owner permissions.');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Application $application): bool
    {
        return $this->isAdminOfApplicationTeam($user, $application);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Application $application): bool
    {
        return $this->isAdminOfApplicationTeam($user, $application);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Application $application): bool
    {
        return $this->isAdminOfApplicationTeam($user, $application);
    }

    /**
     * Determine whether the user can deploy the application.
     */
    public function deploy(User $user, Application $application): bool
    {
        $teamId = $this->applicationTeamId($application);

        return $teamId !== null && $user->teams->contains('id', $teamId);
    }

    /**
     * Determine whether the user can manage deployments.
     */
    public function manageDeployments(User $user, Application $application): bool
    {
        return $this->isAdminOfApplicationTeam($user, $application);
    }

    /**
     * Determine whether the user can manage environment variables.
     */
    public function manageEnvironment(User $user, Application $application): bool
    {
        return $this->isAdminOfApplicationTeam($user, $application);
    }

    /**
     * Determine whether the user can cleanup deployment queue.
     */
    public function cleanupDeploymentQueue(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * The role is checked in the team that owns the application, not the
     * session's current team, so an admin of another team is not an admin here.
     */
    private function isAdminOfApplicationTeam(User $user, Application $application): bool
    {
        $teamId = $this->applicationTeamId($application);

        return $teamId !== null && $user->isAdminOfTeam($teamId);
    }

    private function applicationTeamId(Application $application): ?int
    {
        return $application->team()?->id;
    }
}
