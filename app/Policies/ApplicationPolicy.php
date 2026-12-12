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
        return $this->isAdminOfActingTeam($user);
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
        return true;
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
        return $this->isAdminOfActingTeam($user);
    }

    /**
     * The role must come from the team that owns the application, not from the
     * team selected in the session, so a member of the owning team is denied
     * even while they are an admin of another team.
     */
    private function isAdminOfApplicationTeam(User $user, Application $application): bool
    {
        $teamId = $this->applicationTeamId($application);

        return $teamId !== null && $user->isAdminOfTeam($teamId);
    }

    private function applicationTeamId(Application $application): ?int
    {
        $teamId = data_get($application->team(), 'id');

        return $teamId === null ? null : (int) $teamId;
    }

    /**
     * API requests act for the team bound to the access token; UI requests act
     * for the team selected in the session.
     */
    private function isAdminOfActingTeam(User $user): bool
    {
        $teamId = data_get($user->currentAccessToken(), 'team_id') ?? data_get(currentTeam(), 'id');

        return $teamId !== null && $user->isAdminOfTeam((int) $teamId);
    }
}
