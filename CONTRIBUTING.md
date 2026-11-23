# Cómo contribuir

¡Gracias por querer mejorar el módulo! Este proyecto toca cobros, así que preferimos cambios pequeños, probados y explicados.

## Antes de empezar

- Abre un *issue* con el caso (qué pasó, versión de Magento/Adobe Commerce y del plugin `adb-payment`) antes de un cambio grande.
- **Nunca incluyas** tokens, credenciales, nombres de clientes ni datos personales: ni en el código, ni en los ejemplos, ni en los mensajes de commit. Para ejemplos usa números de orden y de pago ficticios.

## Entorno y pruebas

La lógica de decisión no depende de Magento y se prueba sola:

```bash
composer install
vendor/bin/phpunit -c phpunit.xml.dist
```

El cableado dentro de Magento (cron, plugin, consola) no tiene pruebas automáticas. Si tocas esa parte, **pruébala en un staging** con órdenes reales y `bin/magento knownonline:mp:reconcile --dry-run`, e indícalo en el PR.

## Convenciones

- **Commits** en [Conventional Commits](https://www.conventionalcommits.org/es/v1.0.0/): `fix:`, `feat:`, `docs:`, `test:`, `ci:`, `refactor:`.
- **Versionado** [SemVer](https://semver.org/lang/es/). Las etiquetas de Git son el número de versión **sin prefijo** (`1.0.1`, no `v1.0.1`).
- **Registro de cambios**: actualiza `CHANGELOG.md` (formato [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/)).
- **PHP**: `declare(strict_types=1)`, inyección de dependencias por constructor (nada de `ObjectManager` directo) y PSR-12.
- **Seguro por defecto**: ante la duda o un error de consulta, el módulo no debe cancelar ni registrar nada.

## Pull requests

1. Haz un *fork* y crea una rama desde `main`.
2. Un cambio por PR, con pruebas cuando toca lógica de decisión.
3. Completa la lista de verificación de la plantilla.

## Publicar una versión (mantenedores)

1. Actualizar `CHANGELOG.md` y comprobar que el CI de `main` pasa.
2. Etiquetar con el número de versión sin prefijo y crear el release en GitHub con las notas del `CHANGELOG.md`.
