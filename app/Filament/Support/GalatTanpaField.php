<?php

namespace App\Filament\Support;

use Closure;
use Filament\Notifications\Notification;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Throwable;

use function Livewire\on;

/**
 * The guard that keeps a refusal from ever being silent. When a validation
 * error reaches a Filament page, form or action and its key matches no
 * field of the component's forms (a key the page failed to map, such as a
 * repeater index the service counted that the form keys by uuid), its
 * message is shown as a notification as well. Errors that sit on a field
 * show there only, as before; Livewire still fills the error bag. Applies
 * to every Livewire component with schemas.
 */
final class GalatTanpaField
{
    /**
     * Register the listener; called once from AppServiceProvider::boot().
     */
    public static function daftarkan(): void
    {
        on('exception', function (mixed $target, Throwable $exception, Closure $stopPropagation): void {
            if (! $target instanceof Component || ! $target instanceof HasSchemas || ! $exception instanceof ValidationException) {
                return;
            }

            $pesan = self::pesanTanpaField($target, $exception);

            if ($pesan === []) {
                return;
            }

            Notification::make()
                ->danger()
                ->title($pesan[0])
                ->body(count($pesan) > 1 ? implode(' ', array_slice($pesan, 1)) : null)
                ->send();
        });
    }

    /**
     * The messages of the errors whose key is no field's state path in any
     * of the component's forms (hidden fields included). getCachedSchemas
     * comes from Filament's InteractsWithSchemas, not from the HasSchemas
     * contract; a component without it is left alone.
     *
     * @return list<string>
     */
    private static function pesanTanpaField(HasSchemas $komponen, ValidationException $exception): array
    {
        if (! method_exists($komponen, 'getCachedSchemas')) {
            return [];
        }

        $schemas = array_filter((array) $komponen->getCachedSchemas(), fn (mixed $schema): bool => $schema instanceof Schema);
        $pesan = [];

        foreach ($exception->errors() as $field => $daftar) {
            foreach ($schemas as $schema) {
                if ($schema->getComponentByStatePath($field, withHidden: true, withAbsoluteStatePath: true) !== null) {
                    continue 2;
                }
            }

            foreach ($daftar as $satu) {
                $pesan[] = $satu;
            }
        }

        return $pesan;
    }
}
