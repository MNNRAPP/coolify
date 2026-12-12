<?php

namespace App\Livewire\Project;

use App\Models\Environment;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

class DeleteEnvironment extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $environment_id;

    public bool $disabled = false;

    public string $environmentName = '';

    public array $parameters;

    public function mount()
    {
        try {
            $this->environmentName = $this->findEnvironment()->name;
            $this->parameters = get_route_parameters();
        } catch (\Exception $e) {
            return handleError($e, $this);
        }
    }

    public function delete()
    {
        $this->validate([
            'environment_id' => 'required|int',
        ]);
        $environment = $this->findEnvironment();
        $this->authorize('delete', $environment);

        if ($environment->isEmpty()) {
            $environment->delete();

            return redirectRoute($this, 'project.show', ['project_uuid' => $environment->project->uuid]);
        }

        return $this->dispatch('error', "<strong>Environment {$environment->name}</strong> has defined resources, please delete them first.");
    }

    private function findEnvironment(): Environment
    {
        return Environment::whereRelation('project.team', 'id', currentTeam()->id)
            ->whereKey($this->environment_id)
            ->firstOrFail();
    }
}
