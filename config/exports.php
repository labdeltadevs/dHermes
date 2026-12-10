<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Exportaciones en cola
    |--------------------------------------------------------------------------
    |
    | Los archivos se generan con workers y se guardan en un disco privado.
    | La retención define cuándo `exports:prune` elimina archivo y registro, y
    | el máximo de pendientes evita saturar la cola por usuario.
    |
    */

    'disk' => env('EXPORTS_DISK', 'exports'),

    'retention_days' => (int) env('EXPORTS_RETENTION_DAYS', 7),

    'max_pending_per_user' => (int) env('EXPORTS_MAX_PENDING', 3),

    /*
    | Minutos de tolerancia antes de considerar una exportación en cola como
    | abandonada (sin job en la tabla `jobs`). La recuperación la reencola.
    */
    'recover_grace_minutes' => (int) env('EXPORTS_RECOVER_GRACE', 3),

    /*
    | Minutos sin movimiento para considerar interrumpida una exportación que
    | quedó en «Generando». La recuperación la pasa a fallida.
    */
    'stale_processing_minutes' => (int) env('EXPORTS_STALE_PROCESSING', 15),

];
