<?php

namespace Noo\LaravelRemoteSync\Commands\Concerns;

use InvalidArgumentException;
use Noo\LaravelRemoteSync\Remotes\Remote;
use Noo\LaravelRemoteSync\Remotes\RemoteRegistry;
use Symfony\Component\Console\Input\ArgvInput;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

trait ResolvesRemote
{
    protected function isInteractive(): bool
    {
        return $this->input->isInteractive()
            && ($this->input::class !== ArgvInput::class || (defined('STDIN') && stream_isatty(STDIN)));
    }

    protected function runsInProduction(): bool
    {
        return app()->isProduction();
    }

    protected function resolveRemote(bool $warnOnFailure = false): ?Remote
    {
        $registry = app(RemoteRegistry::class);
        $names = $registry->names();
        $level = $warnOnFailure ? 'warn' : 'error';

        if ($names === []) {
            $this->components->{$level}(__('remote-sync::messages.errors.no_remotes_configured'));

            return null;
        }

        $name = $this->argument('remote');

        if ($name === null && count($names) === 1) {
            $name = $names[0];
        }

        if ($name === null) {
            $default = $registry->defaultName();

            if ($this->isInteractive()) {
                $name = select(
                    label: __('remote-sync::prompts.remote.label'),
                    options: $names,
                    default: in_array($default, $names, true) ? $default : $names[0],
                );
            } elseif ($default !== null && $registry->has($default)) {
                $name = $default;
            } else {
                $this->components->{$level}(__('remote-sync::messages.errors.ambiguous_remote', [
                    'names' => implode(', ', $names),
                ]));

                return null;
            }
        }

        try {
            return $registry->get($name);
        } catch (InvalidArgumentException $e) {
            $this->components->{$level}($e->getMessage());

            return null;
        }
    }

    /**
     * The one confirmation before executing a plan. --force answers yes;
     * non-interactive runs without --force stop here; production runs
     * (with allow_production) escalate to a typed confirmation.
     */
    protected function confirmPlan(string $label): bool
    {
        if ($this->option('force')) {
            return true;
        }

        if (! $this->isInteractive()) {
            $this->components->error(__('remote-sync::messages.errors.confirmation_required'));

            return false;
        }

        if ($this->runsInProduction()) {
            return $this->confirmWithTypedYes($label.' '.__('remote-sync::prompts.confirm.typed_yes_suffix'));
        }

        return confirm(label: $label, default: true);
    }

    protected function confirmWithTypedYes(string $label): bool
    {
        $response = text(
            label: $label,
            placeholder: 'yes',
            required: true,
            validate: fn (string $value) => $value === 'yes' ? null : __('remote-sync::prompts.confirm.validation'),
        );

        return $response === 'yes';
    }
}
