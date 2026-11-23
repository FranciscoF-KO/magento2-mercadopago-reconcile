# Mercado Pago Reconcile para Magento y Adobe Commerce

[![CI](https://github.com/FranciscoF-KO/magento2-mercadopago-reconcile/actions/workflows/ci.yml/badge.svg)](https://github.com/FranciscoF-KO/magento2-mercadopago-reconcile/actions/workflows/ci.yml) [![Licencia: MIT](https://img.shields.io/badge/licencia-MIT-blue.svg)](LICENSE) [![Última versión](https://img.shields.io/github/v/release/FranciscoF-KO/magento2-mercadopago-reconcile)](https://github.com/FranciscoF-KO/magento2-mercadopago-reconcile/releases) [![Packagist](https://img.shields.io/packagist/v/knownonline/module-mercadopago-reconcile)](https://packagist.org/packages/knownonline/module-mercadopago-reconcile)

> Complemento del plugin oficial de Mercado Pago ([`mercadopago/adb-payment`](https://github.com/mercadopago/adb-payment)) que **evita que se pierdan o se cancelen órdenes ya pagadas cuando Mercado Pago demora o no entrega las notificaciones de pago**.

Funciona en **Magento Open Source** y en **Adobe Commerce** (on-premise y Cloud), versiones 2.4.x.

**Resumen en una línea:** cada 10 minutos le pregunta a Mercado Pago por el estado de las órdenes pendientes y registra las que ya figuran aprobadas; y antes de cancelar cualquier orden de Mercado Pago, vuelve a preguntarle. Si Mercado Pago no responde, no cancela.

---

## Tabla de contenidos

1. [El problema](#el-problema)
2. [Por qué es un fix necesario ahora](#por-qué-es-un-fix-necesario-ahora)
3. [Qué hace este módulo](#qué-hace-este-módulo)
4. [Qué se logra](#qué-se-logra)
5. [Garantías de seguridad](#garantías-de-seguridad)
6. [Requisitos y compatibilidad](#requisitos-y-compatibilidad)
   - [Estado de validación](#estado-de-validación)
7. [Instalación](#instalación)
8. [Activación y configuración](#activación-y-configuración)
9. [Cron: grupos y verificación](#cron-grupos-y-verificación)
10. [Uso por línea de comandos](#uso-por-línea-de-comandos)
11. [Convivencia con las notificaciones de Mercado Pago](#convivencia-con-las-notificaciones-de-mercado-pago)
12. [Consumo de recursos](#consumo-de-recursos)
13. [Monitoreo y registros](#monitoreo-y-registros)
14. [Limitaciones: lo que NO hace](#limitaciones-lo-que-no-hace)
15. [Apagar o desinstalar](#apagar-o-desinstalar)
16. [Solución de problemas](#solución-de-problemas)
17. [Desarrollo y pruebas](#desarrollo-y-pruebas)
18. [Aviso legal y licencia](#aviso-legal-y-licencia)

---

## El problema

El plugin oficial de Mercado Pago para Magento/Adobe Commerce depende de las **notificaciones** (webhooks/IPN) que Mercado Pago envía a la tienda para saber que un pago fue aprobado. Mientras esa notificación no llega, la orden queda en estado `new` / `pending` aunque el cliente **ya pagó** y el cobro figure aprobado en Mercado Pago.

A partir del **20/11/2026 (alrededor de las 17:30 GMT-3)** observamos, en tiendas Magento en producción que usan Mercado Pago, que:

- Dejaron de llegar las notificaciones con estado `approved` de los pagos nuevos.
- Seguían llegando las notificaciones `rejected`, `refunded` y los reintentos de pagos antiguos. El endpoint de la tienda respondía con normalidad: **no era un bloqueo de CDN, WAF ni del servidor**.
- Los pagos con tarjeta se completaban igual, porque el cobro devuelve el resultado en la misma solicitud. Los que dependen de la notificación (Checkout Pro, Checkout Credits, Yape, pagos diferidos) quedaban pendientes.

### Qué dice Mercado Pago

La [página de estado de Mercado Pago](https://status.mercadopago.com/) publicó, para **todos los sitios (ALL SITES)**, incidentes relacionados con la entrega de notificaciones de pago, entre otros:

| Incidente publicado | Abierto (GMT-3) | Resuelto (GMT-3) |
|---|---|---|
| ALL SITES - Delay in Webhook Payments notifications | 21/11 16:45 | 22/11 19:34 |
| ALL SITES - Delay in IPN Payments notifications | 21/11 16:42 | 21/11 17:18 |
| ALL SITES - Delay in IPN Payments notifications | 22/11 14:20 | 22/11 14:40 |
| ALL SITES - Delay in IPN Payments notifications | 22/11 15:08 | 22/11 15:48 |


> **Dos precisiones honestas.** (1) Nuestros primeros síntomas son del 20/11, anteriores a la primera publicación de la página de estado. (2) El 23/11, con el último incidente ya marcado como resuelto, todavía veíamos pagos aprobados sin notificación. Revisa la página de estado y tu propio registro de notificaciones para saber cómo está tu caso hoy.

---

## Por qué es un fix necesario ahora

No es solo que las órdenes queden pendientes. Hay tres mecanismos que, con las notificaciones caídas, **cancelan órdenes pagadas**:

1. **Los crons nativos del plugin** `mercadopago_cancel_checkout_pro` y `mercadopago_cancel_checkout_credits` (grupo de cron `mercadopago_adbpayment`, lunes a viernes 09:00 hora de la tienda) cancelan toda orden de Checkout Pro / Credits en `new` cuya preferencia de pago ya venció. **No consultan a Mercado Pago**: asumen que si el pago hubiera sido aprobado, la notificación ya habría movido la orden.
2. **Los crons genéricos de limpieza de pendientes** (módulos de terceros o propios que cancelan órdenes `pending` pasadas N horas) tienen la misma suposición.
3. **La cancelación manual** desde el administrador tampoco avisa si el cobro está aprobado.

Resultado: compradores que pagaron, con la orden cancelada o atascada en `pending`. En las tiendas donde lo detectamos hubo decenas de órdenes pagadas en esa situación en pocos días.

Además, el comando del plugin `mercadopago:order:fetch_status` **no sirve como atajo** para estos casos: exige un identificador de notificación que estas órdenes nunca recibieron.

---

## Qué hace este módulo

### 1. Registro de pagos aprobados (cron cada 10 minutos)

`knownonline_mp_reconcile_approved` busca las órdenes de Mercado Pago en `new/pending` (creadas hace entre 3 minutos y 72 horas) y, para cada una:

1. Consulta a Mercado Pago los pagos de la orden por su **referencia externa** (`external_reference` = número de orden), con las credenciales que el plugin ya tiene configuradas para esa tienda.
2. Si hay **un único pago aprobado**, obtiene la notificación equivalente (`P-<id de pago>` para tarjeta, Yape y similares; `M-<id de merchant order>` para Checkout Pro y Credits).
3. Verifica que **la referencia coincida con la orden y que el monto aprobado coincida con el total** (tolerancia de 1 unidad en monedas sin decimales como CLP).
4. Registra el pago ejecutando el mismo `FetchStatus` del plugin oficial, es decir, **el mismo camino de código que una notificación real**: genera factura, captura y avanza la orden a `processing`.

### 2. Cancelación protegida (reemplaza los crons nativos)

Reemplaza los dos crons nativos por versiones con el mismo nombre y horario que, antes de cancelar, consultan a Mercado Pago:

- Hay un pago **aprobado** → lo registra en lugar de cancelar.
- Hay un pago **en curso** (`pending`, `in_process`, `authorized`, `in_mediation`) o un reembolso/contracargo → **no cancela**.
- **No hay pagos**, o solo rechazados/cancelados → cancela como antes.
- **Error al consultar** (API caída, sin credenciales) → **no cancela**.

### 3. Guardia sobre `Order::cancel()`

Un plugin sobre `Magento\Sales\Model\Order::cancel` impide cancelar una orden `new` de Mercado Pago, de más de 10 minutos, si Mercado Pago tiene un pago aprobado o en curso, o si no se pudo consultar. Cubre **todos los caminos que cancelan sin consultar**: crons de limpieza de terceros, cancelación manual en el admin y comandos de consola. En el admin se muestra un mensaje claro; los crons lo registran y continúan con la siguiente orden.

### 4. Comando de consola

`bin/magento knownonline:mp:reconcile` con `--dry-run` para ver qué haría sin modificar nada.

### Flujo

```
                     ┌─────────────────────────────────────────────┐
  Cliente paga ─────▶│  Mercado Pago   (cobro APROBADO)            │
                     └───────┬─────────────────────────┬───────────┘
          notificación       │                         │  consulta por API
         (demorada / no llega)                         │  (cada 10 min y antes de cancelar)
                             ▼                         ▼
                  ┌────────────────────┐     ┌──────────────────────────┐
                  │ Plugin oficial     │     │ Mercado Pago Reconcile   │
                  │ adb-payment        │     │ (este módulo)            │
                  └─────────┬──────────┘     └────────────┬─────────────┘
                            └──────────┬──────────────────┘
                                       ▼
                        FetchStatus del plugin (mismo código)
                                       ▼
                    Orden registrada: factura + captura + processing
```

---

## Qué se logra

- **Las órdenes pagadas salen de `pending` en minutos**, sin esperar la notificación.
- **Ninguna orden pagada se cancela por error**: ni por los crons nativos, ni por limpiezas de terceros, ni a mano.
- **La tienda sigue operando con normalidad mientras Mercado Pago tiene problemas.** Cuando se normalice, el módulo queda como red de seguridad sin interferir.
- Es **idempotente y seguro de combinar** con las notificaciones reales (ver [Convivencia](#convivencia-con-las-notificaciones-de-mercado-pago)).
- Con la misma lógica se recuperaron **más de cien órdenes pagadas** en tiendas de producción reales durante los primeros días del incidente.

---

## Garantías de seguridad

| Garantía | Cómo |
|---|---|
| Solo actúa sobre pagos aprobados | Si Mercado Pago no confirma `approved`, no registra nada |
| No se confunden órdenes | Debe coincidir `external_reference` con el número de orden y el monto aprobado con el total |
| Pagos dobles no se tocan | Con más de un pago aprobado para la misma orden, la omite y registra una advertencia para revisión manual |
| Ante la duda, no cancela | Error de API, credenciales ausentes o pago en curso bloquean la cancelación |
| No usa credenciales nuevas | Reutiliza las del plugin oficial, por tienda |
| Sin cambios de esquema | No crea tablas ni migraciones |
| Sin concurrencia | El cron usa un candado global y **cada orden tiene su propio candado** (cron, consola y crons de cancelación protegidos lo comparten): la misma orden no la procesan dos procesos a la vez desde este módulo |
| Corridas acotadas | Cada corrida tiene un **límite de tiempo** y se **detiene tras 5 errores seguidos**, así que una API de Mercado Pago lenta o caída no deja el cron colgado horas |
| Probado en seco | `--dry-run` consulta a Mercado Pago sin modificar órdenes |

---

## Requisitos y compatibilidad

| | |
|---|---|
| Plataforma | Magento Open Source o Adobe Commerce 2.4.x (on-premise o Cloud) |
| PHP | 8.1 o superior |
| Plugin de Mercado Pago | [`mercadopago/adb-payment`](https://github.com/mercadopago/adb-payment) `>=1.15 <2.0` (probado con 1.15.4 y 1.15.7) |
| Métodos de pago | Los del plugin: tarjeta (`cc`, `cc_vault`), Checkout Pro, Checkout Credits, Yape, etc. (`mercadopago_adbpayment*`) |
| Moneda | Cualquiera. Tolerancia de 1 unidad en CLP; exacta (con 0,011) en monedas con decimales |

> **Importante:** el módulo usa clases internas del plugin oficial (`FetchStatus`, `MPApi\Notification`, `Gateway\Config\Config`). Una versión futura del plugin que las cambie podría requerir actualizar este módulo. Fíjate en la versión del plugin que usas.

### Estado de validación (1.0.0)

Esto es lo que se verificó antes de publicar la 1.0.0, y lo que no:

**Verificado**

- **Ejecución en seco del código empaquetado dentro de tiendas de producción reales**, contra la API real de Mercado Pago y con órdenes reales, sin modificar nada (34 verificaciones, todas correctas): búsqueda y clasificación de pagos, validación de referencia y monto, `--dry-run`, resumen del cron, exclusión entre procesos distintos mediante el candado por orden, corte tras 5 errores seguidos, consulta de órdenes vencidas, y la guardia rechazando la cancelación de una orden realmente pagada.
- **Registro de pagos aprobados en producción**: la misma lógica de búsqueda por referencia, `P-`/`M-` y validaciones registró más de cien órdenes pagadas en tiendas reales.
- **Reemplazo de los crons nativos**: comprobado con el motor de fusión de configuración de Magento (el job aparece una sola vez, con la clase protegida).
- Pruebas unitarias de la lógica de decisión, con CI en PHP 8.1, 8.2 y 8.3.

**No verificado todavía** (te lo decimos para que lo tengas en cuenta)

- La **cancelación real** de una orden sin pagos a través de los crons protegidos se probó con un sustituto que nunca cancela; el camino de cancelación es el mismo `OrderManagementInterface::cancel` que usan otros módulos.
- La **compilación DI** (`setup:di:compile`) y la **intercepción real de `Order::cancel()`** del paquete instalado con Composer.

Por eso, como con cualquier módulo de pagos: **instálalo primero en staging**, compílalo y haz una prueba en seco antes de pasarlo a producción.

---

## Instalación

### Con Composer (recomendado)

El paquete está en [Packagist](https://packagist.org/packages/knownonline/module-mercadopago-reconcile), así que no hace falta añadir ningún repositorio:

```bash
composer require knownonline/module-mercadopago-reconcile:^1.0
bin/magento module:enable KnownOnline_MercadoPagoReconcile
bin/magento setup:upgrade
bin/magento setup:di:compile        # en modo producción
bin/magento cache:flush
```

### Manual

Copia el contenido del repositorio en `app/code/KnownOnline/MercadoPagoReconcile/` y ejecuta los mismos comandos de habilitación, `setup:upgrade`, compilación y `cache:flush`.

### Magento Cloud / pipelines de despliegue

Basta con incluir el módulo en el repositorio (o la dependencia en `composer.lock`) y en `app/etc/config.php` (`'KnownOnline_MercadoPagoReconcile' => 1`). No requiere variables ni servicios adicionales.

---

## Activación y configuración

El cron de registro de pagos es **opt-in** (apagado por defecto), para que instalar el módulo no empiece a modificar órdenes sin que lo decidas. **Las protecciones de cancelación (crons reemplazados y guardia) están siempre activas.**

Primero haz una prueba en seco:

```bash
bin/magento knownonline:mp:reconcile --dry-run
```

Luego habilita el cron. El módulo **no tiene pantalla en el administrador a propósito** (evita tocar la ACL de Magento); la configuración se define en `app/etc/config.php` o `app/etc/env.php`:

```php
'system' => [
    'default' => [
        'knownonline_mp_reconcile' => [
            'general' => [
                'enabled'         => '1',
                'max_age_hours'   => '72',
                'min_age_minutes' => '3',
                'batch_limit'     => '300',
            ],
        ],
    ],
],
```

Alternativas: variable de entorno (`CONFIG__DEFAULT__KNOWNONLINE_MP_RECONCILE__GENERAL__ENABLED=1`, útil en Magento Cloud) o una fila en `core_config_data` (scope `default`) seguida de `bin/magento cache:clean config`. Ojo: `bin/magento config:set` no reconoce estas rutas porque el módulo no declara `system.xml`.

| Parámetro | Por defecto | Qué hace |
|---|---|---|
| `enabled` | `0` | Activa el cron de registro de pagos aprobados |
| `max_age_hours` | `72` | Solo revisa órdenes creadas dentro de esta ventana |
| `min_age_minutes` | `3` | Deja pasar este tiempo antes de revisar una orden nueva (para no competir con la notificación normal) |
| `batch_limit` | `300` | Máximo de órdenes por corrida |

---

## Cron: grupos y verificación

Los crons nativos del plugin viven en el grupo **`mercadopago_adbpayment`**. Para **reemplazarlos** (y no duplicarlos), este módulo declara sus versiones protegidas en **ese mismo grupo y con el mismo nombre**. Si los declararas en otro grupo, el job original seguiría existiendo y podría ejecutarse sin consultar a Mercado Pago.

Tu `cron:run` debe ejecutar ambos grupos: `default` (donde corre el registro de pagos) y `mercadopago_adbpayment`. `bin/magento cron:run` sin `--group` ya ejecuta todos. Si en tu servidor ejecutas los grupos por separado, asegúrate de tener ambas líneas:

```cron
* * * * * php /ruta/a/magento/bin/magento cron:run
* * * * * php /ruta/a/magento/bin/magento cron:run --group=mercadopago_adbpayment
```

### Verificar que el reemplazo funcionó

Después de desplegar, cada job debe aparecer **una sola vez** y apuntar a la clase protegida:

```php
<?php
require 'app/bootstrap.php';
$b = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER);
$jobs = $b->getObjectManager()->get(\Magento\Cron\Model\ConfigInterface::class)->getJobs();
foreach (['mercadopago_cancel_checkout_pro', 'mercadopago_cancel_checkout_credits'] as $name) {
    $found = [];
    foreach ($jobs as $group => $list) {
        foreach ($list as $jobName => $job) {
            if ($jobName === $name) { $found[] = $group . ' -> ' . $job['instance']; }
        }
    }
    echo $name . ': ' . count($found) . ' entrada(s) ' . implode(' | ', $found) . PHP_EOL;
}
```

Esperado: `1 entrada(s) mercadopago_adbpayment -> KnownOnline\MercadoPagoReconcile\Cron\GuardedCancelCheckoutPro` (y su equivalente de Credits). Si ves `2`, el reemplazo no se aplicó.

También puedes comprobar que el cron corre:

```sql
SELECT status, scheduled_at, executed_at, finished_at
FROM cron_schedule
WHERE job_code = 'knownonline_mp_reconcile_approved'
ORDER BY scheduled_at DESC LIMIT 5;
```

---

## Uso por línea de comandos

```bash
# Ver qué órdenes se registrarían, sin modificar nada
bin/magento knownonline:mp:reconcile --dry-run

# Registrar las órdenes candidatas (últimas 72 horas, máximo 300)
bin/magento knownonline:mp:reconcile

# Solo órdenes concretas (se ignora el filtro de antigüedad)
bin/magento knownonline:mp:reconcile --orders="100000123;100000124"

# Ajustar la ventana y el tope
bin/magento knownonline:mp:reconcile --max-age-hours=24 --limit=50
```

Salida de ejemplo:

```
DRY-RUN - 3 candidate order(s)
100000123 | MP 123456789012 | mp_status=approved | would_register
100000124 | MP - | mp_status=no_payments | not_approved
100000125 | MP 123456789034 | mp_status=approved | would_register
```

Resultados posibles: `would_register`, `registered`, `not_approved`, `skipped` (revisión manual: pagos duplicados, monto o referencia que no coinciden) y `error`.

---

## Convivencia con las notificaciones de Mercado Pago

Puede convivir con las notificaciones directas, y está diseñado para eso:

- **Solo toca órdenes en `new/pending`.** Si la notificación llega primero, la orden sale de `pending` y el módulo la ignora.
- **Espera `min_age_minutes` (3 por defecto)** antes de mirar una orden nueva, para no interferir con la notificación normal, que para tarjeta suele llegar en segundos.
- **Si el módulo registra primero**, la notificación tardía pasa por la misma rutina del plugin, que no genera una segunda factura cuando ya existe una con ese identificador de transacción.
- **Pagos dobles:** con más de un pago aprobado para la misma orden, el módulo no decide por ti: la omite y deja una advertencia.
- **Reembolsos y contracargos** cuentan como pago en curso y bloquean la cancelación.

> Recomendamos, en las primeras horas después de que Mercado Pago se normalice, comprobar que no haya órdenes con más de una factura o con el comentario *"Registered notification about captured amount"* repetido:
>
> ```sql
> SELECT order_id, COUNT(*) FROM sales_invoice GROUP BY order_id HAVING COUNT(*) > 1;
> ```

---

## Consumo de recursos

Es bajo, pero no nulo. Mediciones y estimaciones reales:

- **Cron de registro:** una consulta a Mercado Pago por orden candidata, cada 10 minutos. Medido: **0 s** por corrida sin candidatas, y **1 a 2 s** por corrida con ~20 candidatas. Con ~200 candidatas (estimación a partir de esos tiempos) serían del orden de **10 a 20 s**, casi todo esperando la red; un solo proceso (candado), memoria mínima.
- **Consultas a Mercado Pago:** unas 20 por minuto con 200 candidatas, muy por debajo de lo que suele aceptar una API de pagos (no hemos verificado el límite exacto de Mercado Pago).
- **Base de datos:** una consulta por corrida sobre `sales_order` + `sales_order_payment` con filtros de estado y fecha; despreciable.
- **Guardia de cancelación:** una consulta a Mercado Pago por cada cancelación de una orden de Mercado Pago de más de 10 minutos. Un cron que cancele cientos de órdenes de golpe haría cientos de consultas seguidas (unos minutos, una vez cada varias horas).

**Cómo reducirlo** si tu tienda genera muchas órdenes abandonadas: baja `max_age_hours` (por ejemplo a 24 o 48; los pagos aprobados tarde, como Yape, aparecen en horas, no en días) y/o `batch_limit`.

---

## Monitoreo y registros

Todos los mensajes llevan el prefijo `[KnownOnline_MercadoPagoReconcile]` y van al registro estándar de Magento (`var/log/system.log`):

```bash
grep "KnownOnline_MercadoPagoReconcile" var/log/system.log | tail -50
```

Atención a:

- `warning ... manual review needed` → una orden con más de un pago aprobado.
- `warning ... skipped: approved amount ... differs` → monto distinto al total; revisar.
- `error ... is not cancelled, the MP lookup failed` → Mercado Pago o las credenciales fallan. Es la reacción correcta (no cancelar), pero las órdenes quedarán pendientes hasta que se arregle: conviene alertar.
- `Cron finished: {"registered":N,...}` → resumen de cada corrida.

Si el job figura `missed` seguido en `cron_schedule`, el grupo `default` está saturado. Puedes mover el job de registro al grupo `mercadopago_adbpayment`, que suele tener su propio proceso.

---

## Limitaciones: lo que NO hace

- **No reactiva órdenes que ya estaban canceladas.** Una orden cancelada rechaza el pago aprobado ("Status (MP) approved cannot update status (Adobe) canceled"). Reactivarlas implica devolverlas a `new`, restaurar cantidades y reservas de stock y volver a registrar el pago; es un procedimiento manual y delicado que depende de cada tienda.
- **No arregla el problema de Mercado Pago**: es un paliativo para operar mientras tanto.
- **Asume que `external_reference` es el número de orden**, que es lo que configura el plugin oficial.
- **Pagos divididos o con más de un pago aprobado** requieren revisión manual.
- **No crea envíos ni cambia estados de logística.** Solo registra el pago.
- Depende de clases internas del plugin oficial (ver [Requisitos](#requisitos-y-compatibilidad)).

---

## Apagar o desinstalar

- **Detener el registro de pagos:** `enabled = 0` y `bin/magento cache:clean config`. Las protecciones de cancelación siguen activas.
- **Quitar el módulo por completo:** `bin/magento module:disable KnownOnline_MercadoPagoReconcile`, `setup:upgrade`, compilar y limpiar caché. No hay tablas ni datos que borrar.

> **Cuidado:** al quitar el módulo vuelven los crons nativos del plugin, que cancelan órdenes sin consultar a Mercado Pago. Hazlo solo cuando Mercado Pago esté entregando las notificaciones con normalidad.

---

## Solución de problemas

| Síntoma | Causa probable | Qué hacer |
|---|---|---|
| `No Mercado Pago credentials for store N` | La tienda no tiene credenciales del plugin | Configura el plugin oficial para esa tienda |
| `Mercado Pago answered HTTP 401/403` | Credenciales vencidas o sin permiso | Renueva las credenciales en el plugin |
| El job nativo aparece 2 veces | Los crons se declararon en otro grupo | Verifica que `etc/crontab.xml` use el grupo `mercadopago_adbpayment` |
| `skipped: approved amount X differs from the order total Y` | El cobro no coincide con el total | Revisión manual (descuento, cuotas, moneda) |
| Una orden no se cancela desde el admin | La guardia detectó un pago aprobado o en curso | Revisa el pago en Mercado Pago; es el comportamiento esperado |
| El cron figura `missed` | Grupo `default` saturado | Ver [Monitoreo](#monitoreo-y-registros) |

---

## Desarrollo y pruebas

La lógica de decisión (`PaymentStatusClassifier` y `NotificationMatcher`) no depende de Magento y tiene pruebas unitarias que se pueden ejecutar solas:

```bash
composer require --dev phpunit/phpunit
vendor/bin/phpunit -c phpunit.xml.dist
```

Dentro de un proyecto Magento también corren con su arnés de pruebas unitarias (`dev/tests/unit`). El flujo completo (cron, plugin, consola) se probó en producción; no hay pruebas de integración con Mercado Pago en este repositorio.

Las contribuciones son bienvenidas: lee [CONTRIBUTING.md](CONTRIBUTING.md), abre un *issue* con el caso y, si puedes, un *pull request* con pruebas. Para vulnerabilidades, usa el reporte privado descrito en [SECURITY.md](SECURITY.md).

---

## Aviso legal y licencia

- Este proyecto **no está afiliado a Mercado Pago ni a Adobe**. "Mercado Pago" y "Adobe Commerce" son marcas de sus titulares.
- Es un **complemento** del [plugin oficial](https://github.com/mercadopago/adb-payment) (licencia OSL-3.0); no lo reemplaza ni lo modifica, y lo requiere instalado.
- Se entrega **tal cual**, sin garantías. Prueba en un entorno de staging antes de producción y revisa el código: modifica órdenes y cancela o evita cancelar pedidos.
- Licencia: [MIT](LICENSE).

Mantenido por [Known Online](https://www.knownonline.com).
