# Política de seguridad

Este módulo toca cobros y cancelaciones de órdenes, así que tomamos en serio los reportes de seguridad.

## Versiones con soporte

| Versión | Soporte |
|---|---|
| 1.x | Correcciones de seguridad y de errores |

## Cómo reportar una vulnerabilidad

**No abras un issue público.** Usa el [reporte privado de vulnerabilidades de GitHub](https://github.com/FranciscoF-KO/magento2-mercadopago-reconcile/security/advisories/new) de este repositorio. Incluye, si puedes:

- Qué componente afecta (cron, plugin de cancelación, comando de consola) y en qué versión.
- Pasos para reproducirlo, y el impacto (por ejemplo, órdenes pagadas canceladas o pagos registrados de otra orden).

Haremos lo posible por responder rápido, coordinar una corrección y acreditarte, si lo deseas, cuando se publique.

## Qué no debes publicar nunca

Tokens o credenciales de Mercado Pago, contenido de `app/etc/env.php`, volcados de base de datos ni datos de clientes. Si los pegaste por error en un issue o un PR, avísanos de inmediato por el reporte privado y **rota esas credenciales**.

## Cómo está pensado el módulo

- Reutiliza las credenciales del plugin oficial y no guarda credenciales propias.
- No expone endpoints web: solo cron, un comando de consola y un plugin interno.
- Ante cualquier duda o error de consulta a Mercado Pago, **no cancela** una orden.
