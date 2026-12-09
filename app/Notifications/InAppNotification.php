<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Base de los avisos internos (campanita). Todos usan solo el canal de base
 * de datos: el sistema no envía correo.
 */
abstract class InAppNotification extends Notification
{
    /**
     * @param  object  $notifiable
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return ['database'];
    }

    /**
     * @param  object  $notifiable
     * @return array<string, mixed>
     */
    public function toDatabase($notifiable): array
    {
        return $this->payload($notifiable);
    }

    /**
     * @return array{
     *     kind: string,
     *     title: string,
     *     message: string,
     *     url: string|null,
     *     action_label: string|null,
     *     tenant_id: string|null,
     *     tenant_name: string|null
     * }
     */
    abstract protected function payload(object $notifiable): array;
}
