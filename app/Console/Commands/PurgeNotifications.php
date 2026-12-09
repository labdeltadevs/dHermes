<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

#[Signature('notifications:purge {--days= : Antigüedad mínima en días} {--all : Incluye las que siguen sin leerse}')]
#[Description('Elimina los avisos de la campanita ya leídos y antiguos')]
class PurgeNotifications extends Command
{
    public function handle(): int
    {
        $raw = $this->option('days');
        $days = max(1, (int) (is_string($raw) && $raw !== '' ? $raw : 90));
        $cutoff = now()->subDays($days);
        $all = (bool) $this->option('all');

        $query = DatabaseNotification::query()
            ->where('created_at', '<', $cutoff)
            ->when(! $all, fn (Builder $query): Builder => $query->whereNotNull('read_at'));

        $deleted = $query->delete();

        $this->info('Avisos purgados: '.$deleted.' (corte '.$cutoff->format('d/m/Y H:i').').');

        return self::SUCCESS;
    }
}
