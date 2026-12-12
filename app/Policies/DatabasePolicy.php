<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class DatabasePolicy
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
    public function view(User $user, $database): bool
    {
        $teamId = $this->teamIdOf($database);

        return $teamId !== null && $user->teams->contains('id', $teamId);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        // API tokens are scoped to a single team, which may differ from the session's team.
        $teamId = data_get($user->currentAccessToken(), 'team_id') ?? currentTeam()?->id;

        return $teamId !== null && $user->isAdminOfTeam((int) $teamId);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, $database)
    {
        if ($this->isAdminOfDatabaseTeam($user, $database)) {
            return Response::allow();
        }

        return Response::deny('As a member, you cannot update this database.<br/><br/>You need at least admin or owner permissions.');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, $database): bool
    {
        return $this->isAdminOfDatabaseTeam($user, $database);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, $database): bool
    {
        return $this->isAdminOfDatabaseTeam($user, $database);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, $database): bool
    {
        return $this->isAdminOfDatabaseTeam($user, $database);
    }

    /**
     * Determine whether the user can start/stop the database.
     */
    public function manage(User $user, $database): bool
    {
        return $this->isAdminOfDatabaseTeam($user, $database);
    }

    /**
     * Determine whether the user can manage database backups.
     */
    public function manageBackups(User $user, $database): bool
    {
        return $this->isAdminOfDatabaseTeam($user, $database);
    }

    /**
     * Determine whether the user can manage environment variables.
     */
    public function manageEnvironment(User $user, $database): bool
    {
        return $this->isAdminOfDatabaseTeam($user, $database);
    }

    /**
     * The role is checked in the team that owns the database, not the user's
     * currently selected team, so being an admin elsewhere grants nothing here.
     */
    private function isAdminOfDatabaseTeam(User $user, $database): bool
    {
        $teamId = $this->teamIdOf($database);

        return $teamId !== null && $user->isAdminOfTeam($teamId);
    }

    private function teamIdOf($database): ?int
    {
        $teamId = data_get($database?->team(), 'id');

        return $teamId === null ? null : (int) $teamId;
    }
}
