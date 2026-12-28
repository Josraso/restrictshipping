# Restricción de Transportistas

## 1.2.0 — 2026-12-28

Nuevo:

- Hora de corte por día: por ejemplo, los viernes solo hasta las 13:00.
- Festivos para todos los transportistas y vacaciones propias de cada uno, con fechas sueltas, periodos o fechas que se repiten cada año.
- Días distintos según la zona, para cada transportista.
- Restricción solo para los pedidos que llevan productos de ciertas categorías.
- El cliente ve los días y la próxima fecha en que puede elegir el transportista.
- Mensaje al cliente en cada idioma y opción para quitar el aviso de la ficha de producto.
- Configuración nueva: una tabla con todos los transportistas y su estado, y una pantalla para cada uno.

Arreglado:

- En PrestaShop 1.6 y 1.7 los transportistas no se quitaban del pedido.
- Al editar un transportista en PrestaShop se perdía su restricción. Las perdidas se recuperan al actualizar.
- El aviso en OnePageCheckoutPS no salía y podía llegar a ocultar la página.
- Se decía que no había transportistas disponibles aunque quedaran otros.
- Las comillas del mensaje salían con una barra delante.
- Al guardar se borraban los días de los transportistas desactivados.
- La ficha de producto avisaba de transportistas que no llegan a la zona del cliente.
- Si el cliente pagaba con el transportista aún disponible y el pago terminaba después, el pedido podía cambiar de transportista.
- El formulario de configuración podía dar error 404 en PrestaShop 8 y 9.

## 1.1.0 — 2026-12-28

- El módulo avisa cuando hay una versión nueva y se actualiza desde su propia configuración. En PrestaShop 8.1 o superior, también desde el gestor de módulos.
- Nueva descripción del módulo, que explica para qué sirve.

## 1.0.0 — 2025-07-18

- Primera versión: días de la semana disponibles para cada transportista, con avisos en la ficha de producto y en el pedido.
