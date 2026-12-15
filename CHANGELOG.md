# Changelog

## 1.1.0 — 2026-12-15
- Los productos con **precio especial fijo** (por ejemplo «a 9,95 €», sin porcentaje ni importe de rebaja) ahora cuentan como productos en oferta. Antes PrestaShop no los consideraba rebajados y los cupones se acumulaban con ellos.
- Los cupones automáticos (sin código) que se retiran por haber ofertas avisan al cliente **una sola vez** por carrito, en lugar de en cada página.
- La configuración (guardar, lista de cupones, filtros y paginación) ya no da error 404 en PrestaShop 8 y 9.
- Si se actualiza subiendo los archivos por FTP, el módulo repara solo sus hooks, su tabla y los mensajes al abrir la configuración.
- Actualizaciones desde el servidor de josra: aviso de versión nueva y botón «Actualizar ahora» en la configuración (y en el gestor de módulos en PS 8.1+).

## 1.0.0
- Primera versión: los cupones de porcentaje excluyen los productos rebajados (opción nativa de PrestaShop), los de importe se retiran si hay ofertas, lista de cupones que sí pueden acumularse y mensaje configurable por idioma.
