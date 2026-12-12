<?php

namespace App\Livewire\Security;

use App\Models\InstanceSettings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Component;

class ApiTokens extends Component
{
    use AuthorizesRequests;

    private const ABILITIES = ['root', 'write', 'write:sensitive', 'deploy', 'read', 'read:sensitive'];

    public ?string $description = null;

    public $tokens = [];

    public array $permissions = ['read'];

    public $isApiEnabled;

    public bool $canUseRootPermissions = false;

    public bool $canUseWritePermissions = false;

    public function render()
    {
        return view('livewire.security.api-tokens');
    }

    public function mount()
    {
        $this->isApiEnabled = InstanceSettings::get()->is_api_enabled;
        $this->refreshPermissionFlags();
        $this->getTokens();
    }

    private function getTokens()
    {
        $this->tokens = auth()->user()->tokens->sortByDesc('created_at');
    }

    /**
     * The flags are public so the view can use them, which also lets the client
     * overwrite them. Always re-evaluate the policy before relying on them.
     */
    private function refreshPermissionFlags(): void
    {
        $this->canUseRootPermissions = auth()->user()->can('useRootPermissions', PersonalAccessToken::class);
        $this->canUseWritePermissions = auth()->user()->can('useWritePermissions', PersonalAccessToken::class);
    }

    public function updatedPermissions($permissionToUpdate)
    {
        $this->refreshPermissionFlags();
        $this->permissions = array_values(array_intersect($this->permissions, self::ABILITIES));
        $requested = array_merge($this->permissions, (array) $permissionToUpdate);

        if (in_array('root', $requested, true) && ! $this->canUseRootPermissions) {
            $this->dispatch('error', 'You do not have permission to use root permissions.');
            $this->permissions = array_values(array_diff($this->permissions, ['root']));

            return;
        }

        if (array_intersect(['write', 'write:sensitive'], $requested) && ! $this->canUseWritePermissions) {
            $this->dispatch('error', 'You do not have permission to use write permissions.');
            $this->permissions = array_values(array_diff($this->permissions, ['write', 'write:sensitive']));

            return;
        }

        if ($permissionToUpdate == 'root') {
            $this->permissions = ['root'];
        } elseif ($permissionToUpdate == 'read:sensitive' && ! in_array('read', $this->permissions)) {
            $this->permissions[] = 'read';
        } elseif ($permissionToUpdate == 'deploy') {
            $this->permissions = ['deploy'];
        } else {
            if (count($this->permissions) == 0) {
                $this->permissions = ['read'];
            }
        }
        sort($this->permissions);
    }

    public function addNewToken()
    {
        try {
            $this->authorize('create', PersonalAccessToken::class);
            $this->refreshPermissionFlags();

            if (array_diff($this->permissions, self::ABILITIES)) {
                throw new \Exception('Invalid token permissions.');
            }

            // Validate permissions based on user role
            if (in_array('root', $this->permissions) && ! $this->canUseRootPermissions) {
                throw new \Exception('You do not have permission to create tokens with root permissions.');
            }

            if (array_intersect(['write', 'write:sensitive'], $this->permissions) && ! $this->canUseWritePermissions) {
                throw new \Exception('You do not have permission to create tokens with write permissions.');
            }

            $this->validate([
                'description' => 'required|min:3|max:255',
            ]);
            $token = auth()->user()->createToken($this->description, array_values($this->permissions));
            $this->getTokens();
            session()->flash('token', $token->plainTextToken);
        } catch (\Exception $e) {
            return handleError($e, $this);
        }
    }

    public function revoke(int $id)
    {
        try {
            $token = auth()->user()->tokens()->where('id', $id)->firstOrFail();
            $this->authorize('delete', $token);
            $token->delete();
            $this->getTokens();
        } catch (\Exception $e) {
            return handleError($e, $this);
        }
    }
}
