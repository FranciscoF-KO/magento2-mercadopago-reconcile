## Qué cambia y por qué

<!-- Describe el problema que resuelve y el enfoque elegido. Enlaza el issue si existe. -->

## Cómo se probó

- [ ] `phpunit -c phpunit.xml.dist` pasa
- [ ] Probado con `bin/magento knownonline:mp:reconcile --dry-run` en un entorno de staging
- [ ] Si toca cancelaciones o registro de pagos: probado con órdenes reales de staging (indica la versión de Magento/Adobe Commerce y del plugin `adb-payment`)

## Lista de verificación

- [ ] Sin secretos, tokens, nombres de clientes ni datos personales (ni en el código, ni en los ejemplos, ni en los mensajes de commit)
- [ ] Actualicé el `CHANGELOG.md` y el `README.md` si cambia el comportamiento
- [ ] Ante la duda, el código **no cancela** (comportamiento seguro por defecto)
