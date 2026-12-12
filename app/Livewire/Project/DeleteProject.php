<?php

namespace App\Livewire\Project;

use App\Models\Project;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

class DeleteProject extends Component
{
    use AuthorizesRequests;

    public array $parameters;

    #[Locked]
    public int $project_id;

    public bool $disabled = false;

    public string $projectName = '';

    public function mount()
    {
        $this->parameters = get_route_parameters();
        $this->projectName = $this->findProject()->name;
    }

    public function delete()
    {
        $this->validate([
            'project_id' => 'required|int',
        ]);
        $project = $this->findProject();
        $this->authorize('delete', $project);

        if ($project->isEmpty()) {
            $project->delete();

            return redirectRoute($this, 'project.index');
        }

        return $this->dispatch('error', "<strong>Project {$project->name}</strong> has resources defined, please delete them first.");
    }

    private function findProject(): Project
    {
        return Project::whereTeamId(currentTeam()->id)
            ->whereKey($this->project_id)
            ->firstOrFail();
    }
}
