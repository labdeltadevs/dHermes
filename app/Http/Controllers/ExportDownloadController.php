<?php

namespace App\Http\Controllers;

use App\Enums\ExportStatus;
use App\Models\Export;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Entrega un archivo generado en cola. El registro se resuelve sin el scope de
 * empresa porque el pedido puede pertenecer a otra empresa activa del usuario.
 */
final class ExportDownloadController extends Controller
{
    public function __invoke(Request $request, string $export): BinaryFileResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $model = Export::query()
            ->withoutGlobalScope('tenant')
            ->find($export);

        abort_if($model === null, 404);

        Gate::forUser($user)->authorize('download', $model);

        abort_if($model->status !== ExportStatus::Done, 409, 'La exportación todavía no está lista.');
        abort_if($model->hasExpired(), 410, 'La exportación venció. Vuelve a solicitarla.');

        $disk = (string) $model->disk;
        $path = (string) $model->path;

        abort_unless(Storage::disk($disk)->exists($path), 410, 'La exportación venció. Vuelve a solicitarla.');

        $absolute = Storage::disk($disk)->path($path);
        $current = hash_file('sha256', $absolute);

        if (! is_string($current) || ! hash_equals((string) $model->checksum, $current)) {
            $model->update(['status' => ExportStatus::Failed->value, 'error' => 'El archivo no coincidió con su huella SHA-256.']);

            app(AuditLogger::class)->record(
                $model->tenant_id,
                'export.tampered',
                Export::class,
                $model->id,
                ['type' => $model->type->value, 'file_name' => $model->file_name],
                $user,
            );

            abort(410, 'El archivo no pasó la verificación de integridad.');
        }

        app(AuditLogger::class)->record(
            $model->tenant_id,
            'export.downloaded',
            Export::class,
            $model->id,
            ['type' => $model->type->value, 'file_name' => $model->file_name],
            $user,
        );

        return response()->download($absolute, (string) $model->file_name, [
            'Content-Type' => $model->type->contentType(),
            'Cache-Control' => 'no-store, max-age=0',
            'X-Export-Checksum' => (string) $model->checksum,
        ]);
    }
}
