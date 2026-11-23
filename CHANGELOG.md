# Registro de cambios

Formato basado en [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/). Versionado [SemVer](https://semver.org/lang/es/).

## [1.0.0] - 2026-11-23

Primera versión estable.

### Agregado
- Cron `knownonline_mp_reconcile_approved` (cada 10 minutos, opt-in): consulta a Mercado Pago por la referencia de la orden y registra los pagos aprobados usando `FetchStatus` del plugin oficial (`P-<id>` para tarjeta, Yape y similares; `M-<id>` para Checkout Pro y Credits).
- Reemplazo de los crons nativos `mercadopago_cancel_checkout_pro` y `mercadopago_cancel_checkout_credits` (grupo `mercadopago_adbpayment`) por versiones que consultan a Mercado Pago antes de cancelar.
- Plugin sobre `Order::cancel()` que impide cancelar órdenes de Mercado Pago con un pago aprobado o en curso, o cuando Mercado Pago no responde.
- Comando `bin/magento knownonline:mp:reconcile` con `--dry-run`, `--orders`, `--max-age-hours` y `--limit`.
- Validaciones antes de registrar: estado `approved`, referencia igual al número de orden y monto igual al total (tolerancia de 1 unidad en CLP).
- Candado por orden, compartido por el cron, la consola y los crons de cancelación protegidos.
- Límite de tiempo y corte tras errores consecutivos en el cron de registro y en la cancelación protegida; la cancelación protegida examina como máximo 500 órdenes por corrida.
- Traducciones al español (`es_ES`, `es_CL`, `es_PE`, `es_MX`, `es_AR`, `es_CO`) de los mensajes visibles en el administrador.
- Pruebas unitarias de la lógica de decisión (`PaymentStatusClassifier`, `NotificationMatcher`, `RunBudget`) y CI en GitHub Actions.
