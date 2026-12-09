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

];
