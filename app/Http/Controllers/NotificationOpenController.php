<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Abre un aviso de la campanita: lo marca leído, cambia a la empresa del aviso
 * si el usuario sigue siendo miembro y redirige a su destino.
 */
final class NotificationOpenController extends Controller
{
    public function __invoke(Request $request, string $notification): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $model = DatabaseNotification::query()
            ->whereKey($notification)
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $user->id)
            ->first();

        if (! $model instanceof DatabaseNotification) {
            throw new NotFoundHttpException;
        }

        $model->markAsRead();

        $data = $model->data;
        $tenantId = $data['tenant_id'] ?? null;

        if (is_string($tenantId) && $tenantId !== '' && $user->membershipFor($tenantId)?->active === true) {
            $request->session()->put('tenant_id', $tenantId);
        }

        $url = $data['url'] ?? null;

        if (is_string($url) && $url !== '' && str_starts_with($url, '/')) {
            return redirect($url);
        }

        return redirect()->route('notifications.index');
    }
}
