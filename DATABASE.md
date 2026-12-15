# dHermes — Esquema PostgreSQL y contrato de integración SAP B1

Versión 0.7 — 29/10/2026 — Fuente: migraciones PostgreSQL + modelos Eloquent (ultimate truth). 
A diferencia de la v0.6 (20/10/2026), este documento refleja cambios posteriores: status de collection_events como VARCHAR, columnas voucher/proof, erp_docnum/reviewed_by, receipt_applications nullable + índice parcial, cash_session_items unique, two_factor en users, is_platform_admin, roles Spatie con tenant_id/team, índices parciales en invoices.

---

## 1. Alcance

dHermes controla la cartera y las cobranzas de vendedores: consulta de facturas pendientes, registro de cobros,arqueos de caja y verificación pública de comprobantes mediante QR.

Un complemento externo lee SAP Business One y escribe las tablas derivadas de SAP directamente en PostgreSQL. La aplicación no se conecta a SAP ni ejecuta importaciones. La aplicación sí escribe sus propias tablas transaccionales (cobros, arqueos, códigos de verificación y auditoría).

Esta versión no envía cobros al ERP. El administrador revisa cada cobro informado, registra el cobro manualmente en SAP Business One e ingresa el DocNum resultante para aceptarlo. Las tablas `receipts` y `receipt_applications` se siguen importando, pero ya no se usan para conciliar cobros.

## 2. Decisiones de diseño

- Esquema único `dhermes`; `search_path = dhermes,public`.
- PostgreSQL es la única base soportada en producción. Los tests usan SQLite en memoria y una suite PostgreSQL separada.
- **No se usa RLS.** El aislamiento por empresa se aplica en la capa de aplicación: `CurrentTenant`, global scope `BelongsToTenant`, policies y consultas con `tenant_id` explícito.
- Todas las tablas de dominio llevan `tenant_id`. Las referencias entre tablas de dominio usan FK compuestas `(tenant_id, id)` para impedir cruces entre empresas.
- Los identificadores internos son UUID (`gen_random_uuid()` en PostgreSQL). Las claves SAP se conservan como texto y no se inventa una segunda clave externa.
- Los importes usan `NUMERIC(19,6)`. Cada documento guarda el importe en moneda de documento y, opcionalmente, en moneda local. No se suman columnas de monedas distintas: la consulta elige una base (`total`/`paid`/`balance` o `local_*`).
- La pertenencia a una empresa vive en `tenant_users`. Un usuario puede pertenecer a varias empresas y tener un rol distinto en cada una.
- **Spatie Laravel Permission v8** con teams: los roles y permisos por empresa llevan `tenant_id` como `team_foreign_key` en tablas `roles`, `permissions`, `model_has_roles`, `model_has_permissions`. Sin `team_id` nulo, los roles Spatie no son aplicables a nivel global.
- `users.is_platform_admin` (boolean, default false) distingue al administrador de plataforma del admin de tenant. Los platform admins pueden permanecer logueados sin membresía activa (bypass en `EnsureUserCanAccess`).
- Los roles Spatie por tenant se provisionan automáticamente al crear el tenant (`TenantObserver` → `provisionTenant`).

## 3. Tablas

| Tabla | Origen | Escritura |
|---|---|---|
| `tenants` | Configuración | Aplicación |
| `users` | Configuración | Aplicación |
| `tenant_users` | Configuración | Aplicación |
| `sales_reps` | `OSLP` | Complemento externo |
| `customers` | `OCRD` | Complemento externo |
| `invoices` | `OINV` | Complemento externo |
| `receipts` | `ORCT` | Complemento externo |
| `receipt_applications` | `RCT2` (`InvType = '13'`) | Complemento externo |
| `delivery_notes` | `ODLN` | Complemento externo |
| `delivery_note_invoices` | `INV1` (líneas de factura que referencian la entrega) | Complemento externo |
| `collection_events` | Operación dHermes | Aplicación |
| `collection_event_invoices` | Operación dHermes | Aplicación |
| `cash_sessions` | Operación dHermes | Aplicación |
| `cash_session_items` | Operación dHermes | Aplicación |
| `verification_codes` | Operación dHermes | Aplicación |
| `audit_events` | Operación dHermes | Aplicación |
| `exports` | Operación dHermes | Aplicación (cola) |
| `notifications` | Operación dHermes | Aplicación (campanita) |
| `roles` | Spatie | Aplicación (via TenantObserver) |
| `permissions` | Spatie | Aplicación (via TenantObserver) |
| `model_has_roles` | Spatie | Aplicación |
| `model_has_permissions` | Spatie | Aplicación |
| `role_has_permissions` | Spatie | Aplicación |
| `sessions`, `cache`, `jobs`, `cache_locks`, `job_batches`, `failed_jobs` | Laravel estándar | Laravel |

Las tablas estándar de Laravel (`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions`, `password_reset_tokens`) también viven en `dhermes`.

## 4. Diccionario de columnas

Todas las tablas tienen `created_at` y `updated_at` (`TIMESTAMPTZ`) salvo las tablas estándar de Laravel, que conservan sus columnas habituales. Todas las tablas de dominio tienen `id UUID` como PK.

### 4.1 `tenants`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `code` | `VARCHAR` único | No | — |
| `name` | `VARCHAR` | No | — |
| `tax_id` | `VARCHAR` | Sí | — |
| `timezone` | `VARCHAR` | No | — |
| `local_currency` | `CHAR(3)` | No | — |
| `active` | `BOOLEAN` | No | `true` |

### 4.2 `users`

Identidad global de acceso. No contiene `password`; usa `password_hash`.

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `name` | `VARCHAR` | No | — |
| `email` | `VARCHAR` único | No | — |
| `auth_subject` | `VARCHAR` único | Sí | — |
| `password_hash` | `VARCHAR` | Sí | — |
| `active` | `BOOLEAN` | No | `true` |
| `remember_token` | `VARCHAR(100)` | Sí | — |
| `is_platform_admin` | `BOOLEAN` | No | `false` |
| `two_factor_secret` | `TEXT` | Sí | — |
| `two_factor_recovery_codes` | `TEXT` | Sí | — |
| `two_factor_confirmed_at` | `TIMESTAMPTZ` | Sí | — |

### 4.3 `tenant_users`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `user_id` | `UUID` FK `users` | No | — |
| `role` | `admin`, `supervisor`, `seller`, `collector` | No | — |
| `city` | `VARCHAR(120)` | Sí | — |
| `sales_rep_id` | `UUID` FK `sales_reps` | Sí | — |
| `active` | `BOOLEAN` | No | `true` |

Restricción única `(tenant_id, user_id)`. Solo `seller` requiere `sales_rep_id`; `collector` se identifica con `user_id`. `city` es un atributo de la membresía: agrupa usuarios y se usa como filtro de reportes de cobranza.

### 4.4 `sales_reps`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `slpcode` | `VARCHAR` | No | — |
| `name` | `VARCHAR` | No | — |
| `email` | `VARCHAR` | Sí | — |
| `active` | `BOOLEAN` | Sí | — |

Restricción única `(tenant_id, slpcode)`.

### 4.5 `customers`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `cardcode` | `VARCHAR` | No | — |
| `name` | `VARCHAR` | No | — |
| `tax_id`, `phone`, `email`, `address` | `VARCHAR` | Sí | — |
| `sales_rep_id` | `UUID` FK `sales_reps` | Sí | — |
| `collector_user_id` | `UUID` FK `users` | Sí | — |
| `currency` | `CHAR(3)` | Sí | — |
| `credit_limit` | `NUMERIC(19,6)` | Sí | — |
| `active` | `BOOLEAN` | Sí | — |

Restricción única `(tenant_id, cardcode)`. `collector_user_id` define qué usuarios con rol `collector` ven al cliente.

### 4.6 `invoices`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `docentry` | `VARCHAR` | No | — |
| `number` | `VARCHAR` | No | — |
| `num_at_card` | `VARCHAR(100)` | Sí | — | Referencia del cliente (`OINV.NumAtCard`); se muestra en lugar de `number` en el flujo de cobro y reportes cuando existe |
| `series` | `VARCHAR` | Sí | — |
| `customer_id` | `UUID` FK `customers` | No | — |
| `sales_rep_id` | `UUID` FK `sales_reps` | Sí | — |
| `issue_date` | `DATE` | No | — |
| `due_date` | `DATE` | Sí | — |
| `status` | `open`, `closed`, `unknown` | No | `unknown` |
| `cancelled` | `BOOLEAN` | No | `false` |
| `currency` | `CHAR(3)` | No | — |
| `total`, `paid`, `balance` | `NUMERIC(19,6)` | No | `paid = 0` |
| `local_currency` | `CHAR(3)` | Sí | — |
| `local_total`, `local_paid`, `local_balance` | `NUMERIC(19,6)` | Sí | — |
| `synced_at` | `TIMESTAMPTZ` | Sí | — |

Restricción única `(tenant_id, docentry)`. Una factura está abierta para cobranza cuando `cancelled = false` y `balance > 0`.

**Índice parcial (PostgreSQL):** `(tenant_id, due_date) WHERE cancelled = false AND balance > 0`.

### 4.6.1 `delivery_notes`

Catálogo de notas de remisión (entregas) del ERP. La aplicación solo lo lee para sugerir números válidos al registrar un cobro; la nota efectivamente cobrada se guarda aparte en `invoice_delivery_notes` (cobro regular) o en `collection_events.delivery_note_number` (flash).

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `docentry` | `VARCHAR` | No | — | `ODLN.DocEntry` |
| `number` | `VARCHAR(32)` | No | — | `ODLN.DocNum` como texto; se conservan los ceros a la izquierda |
| `customer_id` | `UUID` FK `customers` | Sí | — | Resuelto desde `ODLN.CardCode` |
| `doc_date` | `DATE` | Sí | — | `ODLN.DocDate` |
| `cancelled` | `BOOLEAN` | No | `false` |
| `synced_at` | `TIMESTAMPTZ` | Sí | — |

Restricción única `(tenant_id, docentry)`. El `number` **no** es único por empresa (puede repetirse entre series): la clave externa es `docentry`. Índices por `(tenant_id, number)` y `(tenant_id, customer_id, number)`. Las notas válidas en el flujo de cobro contienen solo dígitos (1–32).

### 4.6.2 `delivery_note_invoices`

Vínculo entre cada entrega del catálogo y las facturas que la referencian en SAP (`INV1.BaseEntry = ODLN.DocEntry` con `INV1.BaseType = 15`). Solo se usa para priorizar, en las sugerencias del cobro, las notas vinculadas a la factura seleccionada.

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `delivery_note_id` | `UUID` FK `delivery_notes` | No | — |
| `invoice_id` | `UUID` FK `invoices` | No | — |

Restricción única `(tenant_id, delivery_note_id, invoice_id)` y FK compuestas a `delivery_notes` e `invoices`.

### 4.7 `receipts`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `docentry` | `VARCHAR` | No | — |
| `number` | `VARCHAR` | No | — |
| `customer_id` | `UUID` FK `customers` | No | — |
| `receipt_date` | `DATE` | No | — |
| `cancelled` | `BOOLEAN` | No | `false` |
| `currency` | `CHAR(3)` | No | — |
| `total` | `NUMERIC(19,6)` | No | — |
| `local_total` | `NUMERIC(19,6)` | Sí | — |
| `synced_at` | `TIMESTAMPTZ` | Sí | — |

Restricción única `(tenant_id, docentry)`.

### 4.8 `receipt_applications`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `receipt_id` | `UUID` FK `receipts` | No | — |
| `invoice_id` | `UUID` FK `invoices` | No | — |
| `docnum` | `VARCHAR` | Sí | — |
| `invoiceid` | `INTEGER` | Sí | — |
| `instid` | `INTEGER` | Sí | — |
| `docentry` | `VARCHAR` | No | — |
| `invtype` | `VARCHAR(10)` | No | `'13'` |
| `applied_amount` | `NUMERIC(19,6)` | No | — |
| `local_applied_amount` | `NUMERIC(19,6)` | Sí | — |
| `application_date` | `DATE` | Sí | — |
| `synced_at` | `TIMESTAMPTZ` | Sí | — |

**Regla crítica:** Solo se importan aplicaciones con `InvType = '13'`.

Restricción única `(tenant_id, receipt_id, invoice_id, instid)`. Para el **enlace manual**, los campos `docnum`, `invoiceid`, `instid` son **nullable** y existe un índice único parcial:

```sql
CREATE UNIQUE INDEX receipt_applications_manual_link_unique
ON receipt_applications (tenant_id, receipt_id, invoice_id) WHERE instid IS NULL;
```

### 4.9 `collection_events`

Cobro registrado por un vendedor o cobrador.

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `invoice_id` | `UUID` FK `invoices` | Sí, solo flash | — | Factura principal del bloque (primera por vencimiento, número e id); nula únicamente en cobros flash |
| `seller_user_id` | `UUID` FK `users` | No | — |
| `delivered_by_user_id` | `UUID` FK `users` | Sí | — | Usuario par (misma empresa y ciudad que quien registra) que entregó el pedido; `nullOnDelete` |
| `amount` | `NUMERIC(19,6)` | No | — |
| `currency` | `CHAR(3)` | No | — |
| `local_amount` | `NUMERIC(19,6)` | Sí | — |
| `payment_method` | `cash`, `qr`, `deposit_transfer`, `check`, `other` | No | — |
| `collected_on` | `DATE` | No | — |
| `kind` | `full`, `partial` | No | — |
| `verification_version` | `SMALLINT` | No | `1` | `2` en cobros regulares nuevos: la firma incluye la composición del bloque |
| `status` | `VARCHAR(64)` | No | `pending` |
| `erp_docnum` | `VARCHAR(32)` | Sí | — |
| `reviewed_by` | `UUID` FK `users` | Sí | — |
| `reviewed_at` | `TIMESTAMPTZ` | Sí | — |
| `rejection_reason` | `TEXT` | Sí | — |
| `notes` | `TEXT` | Sí | — |
| `voucher_code` | `VARCHAR(64)` | Sí | — |
| `voucher_item` | `SMALLINT` | No | `0` | Posición del cobro dentro de un comprobante compartido; `0` en cobros sueltos |
| `proof_disk` | `VARCHAR(32)` | Sí | — |
| `proof_path` | `VARCHAR(512)` | Sí | — |
| `proof_original_name` | `VARCHAR(255)` | Sí | — |
| `proof_mime_type` | `VARCHAR(127)` | Sí | — |
| `proof_size` | `BIGINT` | Sí | — |

`signature` es un HMAC-SHA256 en hexadecimal sobre el payload canónico del registro (`collection_events` o `cash_sessions`). La clave se configura en `VERIFICATION_HMAC_KEY`; si no se define, se usa `APP_KEY`.

**Historia de estados:** El flujo `matched → verified` fue reemplazado por `erp_docnum` + revisión administrativa. Los estados legacy (`matched`, `verified`, `registered`, `discrepancy`) ya no son válidos en nuevos registros; solo `pending`, `accepted`, `rejected`, `cancelled` son estados activos.

`erp_docnum` es obligatorio a nivel de aplicación al aceptar un cobro, debe ser numérico y es único por empresa. El índice único `(tenant_id, erp_docnum)` permite múltiples valores nulos. `reviewed_by`, `reviewed_at` y `rejection_reason` registran la revisión del administrador o supervisor.

**Índice único parcial para voucher:** en PostgreSQL existe un índice único parcial
`collection_events_tenant_voucher_item_unique_active` sobre `(tenant_id, voucher_code, voucher_item)`
con la condición `WHERE status NOT IN ('cancelled', 'rejected')`. Esto permite reutilizar un
`voucher_code` cuando el cobro original fue anulado o rechazado, manteniendo la integridad
histórica de la fila original. En SQLite (tests) el índice es completo y la validación se hace
a nivel de aplicación en `RegisterCollectionBlock`, `RegisterFlashCollection` y
`RegisterCollectionBatch`.

**Bloques de facturas:** un cobro regular es un único pago (un correlativo, un QR, un voucher, un comprobante, un DocNum y un ítem de arqueo). `amount` es el total del bloque y equivale a la suma de sus líneas en `collection_event_invoices`. Con dos o más facturas el cobro es siempre `full`, todas las facturas pertenecen al mismo cliente y a la misma moneda, y cada línea cobra el saldo completo de su factura; con una sola factura se mantiene el flujo total/parcial existente. `local_amount` es a nivel de bloque: si la moneda del bloque es la moneda local de la empresa el servidor lo iguala al total, y si es moneda extranjera se guarda el importe local indicado sin prorratear por factura. Los registros históricos recibieron una única línea por su factura principal. Si la selección incluye facturas de varios clientes (siempre en una misma moneda), se registra un cobro independiente por cliente dentro de una sola operación atómica. Los cobros de un mismo comprobante comparten `voucher_code` y se numeran con `voucher_item` 1..N; el índice único es `(tenant_id, voucher_code, voucher_item)` (parcial en PostgreSQL), y los cobros sueltos usan `voucher_item = 0`.

**Versiones de firma:** `verification_version = 1` usa el payload histórico con el escalar `invoice_id` (incluye los cobros flash). `verification_version = 2` se usa en los cobros regulares nuevos y firma `version`, el total y la lista ordenada de líneas (`invoice_id` + `amount`); los códigos v1 ya emitidos siguen siendo válidos.

### 4.9.1 `collection_event_invoices`

Líneas de factura de un cobro regular. Una fila por factura incluida en el bloque.

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `collection_event_id` | `UUID` FK `collection_events` | No | — |
| `invoice_id` | `UUID` FK `invoices` | No | — |
| `amount` | `NUMERIC(19,6)` | No | — |
| `position` | `INTEGER` | No | `1` |

Restricción única `(tenant_id, collection_event_id, invoice_id)` y FK compuestas `(tenant_id, collection_event_id)` y `(tenant_id, invoice_id)`. `position` conserva el orden canónico de selección (vencimiento, número e `id`); la primera línea corresponde a `collection_events.invoice_id`.

### 4.10 `cash_sessions`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `seller_user_id` | `UUID` FK `users` | No | — |
| `opened_at` | `TIMESTAMPTZ` | No | — |
| `closed_at` | `TIMESTAMPTZ` | Sí | — |
| `status` | `open`, `submitted`, `approved`, `rejected` | No | `open` |
| `currency` | `CHAR(3)` | No | — |
| `expected_amount` | `NUMERIC(19,6)` | No | `0` |
| `counted_amount` | `NUMERIC(19,6)` | Sí | — |
| `difference` | `NUMERIC(19,6)` | Sí | — |
| `notes` | `TEXT` | Sí | — |
| `approved_by` | `UUID` FK `users` | Sí | — |
| `approved_at` | `TIMESTAMPTZ` | Sí | — |

`difference = counted_amount - expected_amount`.

### 4.11 `cash_session_items`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `cash_session_id` | `UUID` FK `cash_sessions` | No | — |
| `collection_event_id` | `UUID` FK `collection_events` | No | — |
| `payment_method` | `cash`, `qr`, `deposit_transfer`, `check`, `other` | No | — |
| `amount` | `NUMERIC(19,6)` | No | — |
| `reference` | `VARCHAR` | Sí | — |

**Regla crítica:** Un cobro (`collection_event`) solo puede pertenecer a **un** arqueo (`cash_session`). La restricción única `cash_session_items_collection_event_unique` sobre `(collection_event_id, cash_session_id)` (definida en migración `2026_10_21_000001`) garantiza esto.

### 4.12 `verification_codes`

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `verifiable_type` | `VARCHAR` | No | — |
| `verifiable_id` | `UUID` | No | — |
| `code` | `VARCHAR(64)` único | No | — |
| `signature` | `VARCHAR(64)` | No | — |
| `issued_at` | `TIMESTAMPTZ` | No | — |
| `revoked_at` | `TIMESTAMPTZ` | Sí | — |

`signature` es un HMAC-SHA256 en hexadecimal sobre el payload canónico del registro (`collection_events` o `cash_sessions`). La clave se configura en `VERIFICATION_HMAC_KEY`; si no se define, se usa `APP_KEY`.

### 4.13 `audit_events`

La auditoría es solo de inserción. Ninguna policy permite actualizar o eliminar eventos.

| Columna | Tipo | NULL | Default |
|---|---|---|---|
| `tenant_id` | `UUID` FK `tenants` | No | — |
| `actor_user_id` | `UUID` FK `users` | Sí | — |
| `actor_kind` | `user`, `system` | No | — |
| `action` | `VARCHAR` | No | — |
| `entity` | `VARCHAR` | No | — |
| `entity_id` | `VARCHAR` | Sí | — |
| `occurred_at` | `TIMESTAMPTZ` | No | — |
| `details` | `JSONB` | No | `{}` |

### 4.14 `roles` / `permissions` (Spatie Laravel Permission v8)

Dado que el proyecto usa **teams**, los roles y permisos por empresa llevan `tenant_id` como `team_foreign_key`. Sin `team_id` nulo, los roles Spatie no son aplicables a nivel global.

| Tabla | Columna relevante |
|---|---|
| `roles` | `id`, `name`, `guard_name`, `tenant_id` (FK, team) |
| `permissions` | `id`, `name`, `guard_name`, `tenant_id` (FK, team) |
| `model_has_roles` | `role_id`, `model_type`, `model_id`, `tenant_id` (FK, team) |
| `model_has_permissions` | `permission_id`, `model_type`, `model_id`, `tenant_id` (FK, team) |
| `role_has_permissions` | `permission_id`, `role_id` |

### 4.15 `sessions` / `cache` / `jobs` / `cache_locks` / `job_batches` / `failed_jobs`

Columnas estándar de Laravel 13. No detalladas: son gestión interna del framework.

### 4.16 `exports`

Archivos generados en segundo plano por la cola `exports`. El job restaura el `tenant_id` del pedido (sin sesión HTTP), vuelve a autorizar al usuario y guarda el binario en el disco privado `exports` (`storage/app/private/exports`), nunca en URL pública. La descarga recalcula el SHA-256 y lo compara con `checksum` antes de entregar; si no coincide, marca el registro como fallido y audita `export.tampered`.

| Columna | Tipo | Nulo | Default | Nota |
|---|---|---|---|---|
| `id` | `UUID` | No | `gen_random_uuid()` | PK |
| `tenant_id` | `UUID` | No | — | FK `tenants`; unique `(tenant_id, id)` |
| `user_id` | `UUID` | No | — | FK `users`; quien pidió y único autorizado a descargar |
| `type` | `VARCHAR` | No | — | `collection_report_pdf` / `collection_report_xlsx` |
| `status` | `VARCHAR` | No | `queued` | `queued` / `processing` / `done` / `failed` |
| `filters` | `JSONB` | No | — | Filtros del reporte con que se pidió |
| `disk` / `path` | `VARCHAR` | Sí | — | Ubicación privada del archivo |
| `file_name` | `VARCHAR` | Sí | — | Nombre de descarga (el XLSX lleva huella corta) |
| `checksum` | `CHAR(64)` | Sí | — | SHA-256 hex del archivo completo |
| `size_bytes` | `BIGINT` | Sí | — | Tamaño del archivo |
| `error` | `TEXT` | Sí | — | Motivo del fallo, visible para el dueño |
| `finished_at` | `TIMESTAMPTZ` | Sí | — | Fin (éxito o fallo) |
| `expires_at` | `TIMESTAMPTZ` | Sí | — | Vencimiento de descarga; `exports:prune` elimina archivo y fila |

Límite operativo: máximo 3 pedidos activos por usuario (`EXPORTS_MAX_PENDING`); un pedido idéntico en curso se reutiliza.

### 4.17 `notifications`

Avisos internos de la campanita (canal `database`, sin correo). Cada notificación se envía al usuario destinatario y guarda en `data` el título, mensaje, enlace de destino, empresa de origen y severidad (`success` / `warning` / `danger`).

| Columna | Tipo | Nulo | Nota |
|---|---|---|---|
| `id` | `UUID` | No | PK |
| `type` | `VARCHAR` | No | Clase `App\Notifications\...` |
| `notifiable_type` / `notifiable_id` | `VARCHAR` / `UUID` | No | Morph a `users` |
| `data` | `TEXT` (JSON) | No | Payload legible para la UI |
| `read_at` | `TIMESTAMPTZ` | Sí | `NULL` = sin leer; índice compuesto para el contador |

`notifications:purge` elimina los avisos leídos con más de 90 días. El contador de la campanita se refresca por polling cada 30 s.

## 5. Contrato del complemento externo

El complemento debe:

1. Ejecutar cada importación dentro de una transacción y fijar el tenant explícitamente. No depende de `search_path` ni de RLS.
2. Hacer upsert de `sales_reps`, `customers`, `invoices`, `receipts`, `receipt_applications`, `delivery_notes` y `delivery_note_invoices` usando las claves únicas indicadas.
3. Resolver `tenant_id`, `customer_id`, `invoice_id`, `receipt_id` y `delivery_note_id` internos antes de insertar; no escribir UUID ajenos ni cruzar empresas.
4. Conservar `cardcode`, `docentry`, `slpcode`, `docnum`, `invoiceid`, `instid` como texto/originales. No crear una segunda clave externa. En `delivery_notes.number` se conserva el `DocNum` de `ODLN` como texto, incluidos los ceros a la izquierda.
5. Importar de `OINV` solo facturas y de `RCT2` solo aplicaciones con `InvType = '13'`.
6. Tratar facturas, cobros y notas de remisión cancelados con `cancelled = true`; no borrar filas.
7. Actualizar `total`, `paid`, `balance`, `status`, `num_at_card` y `synced_at` en cada sincronización. `num_at_card` se copia desde `OINV.NumAtCard`; si viene vacío se conserva en `NULL` y la app muestra `number`.
8. Registrar incidencias de referencias inexistentes fuera de las tablas de dominio o en el log del complemento; no inventar clientes ni facturas.
9. Cargar `delivery_notes` desde `ODLN` (`DocEntry`, `DocNum` como `number`, `CardCode` resuelto a `customer_id`, `DocDate`, estado cancelada si SAP lo reporta) y `delivery_note_invoices` desde las líneas `INV1` que referencian la entrega (`BaseType = 15`), resolviendo `delivery_note_id` e `invoice_id` internos.

**Reglas de unión:** `OINV.CardCode = OCRD.CardCode`, `ORCT.CardCode = OCRD.CardCode`, `RCT2.DocNum = ORCT.DocEntry`, `RCT2.DocEntry = OINV.DocEntry`, `RCT2.InvType = '13'`, `ODLN.CardCode = OCRD.CardCode`, `INV1.BaseEntry = ODLN.DocEntry` con `INV1.BaseType = 15` e `INV1.DocEntry = OINV.DocEntry`.

## 6. Seguridad y autorización

- El contexto de empresa se resuelve en el middleware `ResolveTenant` a partir de la membresía activa del usuario y se guarda en sesión.
- `BelongsToTenant` aplica un global scope por `tenant_id` y asigna el tenant activo al crear. Sin contexto activo, las consultas de dominio no devuelven filas.
- Las policies verifican pertenencia y rol:
  - `admin` y `supervisor`: cartera completa, aceptación o rechazo de cobros y aprobación dearqueos.
  - `seller`: solo clientes/facturas de su `sales_rep_id`; registra cobros yarqueos propios.
  - `collector`: solo clientes con `collector_user_id` igual a su usuario; registra cobros yarqueos propios.
- Nadie puede eliminar facturas, clientes, cobros ni auditoría desde la aplicación.
- La verificación QR es pública y de solo lectura; el código se limita a caracteres alfanuméricos y la ruta usa `throttle:30,1`.

## 7. Verificación de comprobantes

1. Solo las cobranzas en estado `accepted` y losarqueos aprobados pueden emitir un `verification_codes`.
2. El código impreso apunta a `/verificar/{code}`.
3. La verificación busca el código sin el global scope de tenant, fija el tenant del código y recalcula el HMAC del registro.
4. Resultados: `valid`, `tampered` (firma no coincide), `revoked` (`revoked_at` no nulo) o `not_found` (404).
5. Cambiar cualquier campo firmado invalida el comprobante.
6. En cobros con `verification_version = 2` la firma cubre además la lista de facturas y el importe de cada línea; los comprobantes v1 se recalculan con su payload histórico.

## 8. Pruebas

- `php artisan test` usa SQLite en memoria; cubre tenancy, policies, acciones, consultas y QR.
- `composer test:pg` usa `phpunit.pg.xml` contra PostgreSQL (`dhermes_test`) para validar tipos, FK compuestas y `JSONB`.
- CI ejecuta ambas suites con un servicio PostgreSQL 18.

---

**Nota de migración:** Esta versión (0.7) incorpora cambios migratorios posteriores a la v0.6 (20/10/2026): columnas `voucher_code`/`proof_*` en `collection_events`, `erp_docnum`+`reviewed_by` en `collection_events`, status `status` como VARCHAR en `collection_events`, receipt_applications `docnum`/`invoiceid`/`instid` nullable + índice parcial, `cash_session_items` unique sobre `collection_event_id`, `users.is_platform_admin` y `two_factor_*` campos, y roles Spatie con `tenant_id` como team foreign key.