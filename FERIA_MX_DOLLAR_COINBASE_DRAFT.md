# Feria MX$ propuesta para Coinbase

**Borrador interno · Actualizado el 5 de diciembre de 2026 · No enviado**

## Solicitud de listado comercial: prioridad actual

El 5 de diciembre de 2026 el promotor priorizó comenzar el proceso para que MX$ pueda comercializarse en Coinbase. Este expediente prepara la solicitud de evaluación de un activo. La aparición en Coinbase Wallet móvil permanece pendiente y no se utiliza como prueba de listado comercial.

**Canal:** [formulario oficial para emisores](https://www.coinbase.com/listings/apply), accesible desde [Coinbase Listings](https://www.coinbase.com/issuers/listing). **Estado:** preparación interna iniciada; no hay solicitud enviada, firma, número de expediente ni aceptación de Coinbase. El formulario consulta información del proyecto, del emisor y del representante, e incluye un acuerdo cuya firma corresponde a una persona autorizada.

**Preparado:** identidad técnica, contrato Base Mainnet, evidencia de emisión y distribución, descripción en inglés, respuestas técnicas del formulario y archivos para verificar el código fuente. El acta aportada por el promotor identifica la denominación exacta del emisor propuesto como **PATRIOTIC DEFENSE SYSTEMS, S.A. DE C.V.**, sociedad mexicana con domicilio estatutario en Ciudad de México. Sustituye la referencia abreviada anterior «Patriotic SA de CV». El contacto indicado por el promotor es **guillermogherzig@hotmail.com**. El 5 de diciembre de 2026 confirmó que **Juan Áviles Romero mantiene el cargo de Administrador Único y será quien firme**. También indicó **https://mandaferia.com** como sitio oficial; la consulta de esa fecha encontró una página de estacionamiento de dominio. **Datos por completar:** domicilio corporativo completo, publicación de la web del proyecto, documentación e icono públicos; evidencia corporativa actual en el canal oficial; alcance comercial y controles de emisión. La información no confirmada se conserva como pendiente.

Coinbase publica que no cobra por la solicitud ni por el listado. Evalúa seguridad, cumplimiento, aspectos legales y condiciones comerciales como demanda, adopción y liquidez; admitir ERC-20 en Base no supone aceptar MX$. Presentar el formulario no garantiza aprobación ni un plazo de cotización. Los gastos propios de preparación, asesoría, infraestructura o auditoría son distintos de una tarifa de listado. [Proceso y condiciones de Coinbase](https://www.coinbase.com/issuers/listing).

### Primeros entregables de la candidatura

| Entregable | Responsable de aportar o validar | Estado y evidencia de cierre |
| --- | --- | --- |
| Identidad del emisor y contacto | Promotor / representante autorizado | Denominación, domicilio estatutario y nombramiento cotejados con el acta; continuidad del Administrador Único, firmante, correo y dominio confirmados por el promotor. Faltan evidencia corporativa actual y domicilio completo |
| Respuestas de la solicitud | Preparación técnica + representante | Borradores y datos comprobados en «Datos para la solicitud»; faltan respuestas corporativas y comerciales |
| Ficha pública y código verificable | Preparación técnica + emisor | Código y evidencia local listos; verificación en explorador, contenido del proyecto en mandaferia.com, documentación e icono públicos pendientes |
| Política de emisiones y controles | Emisor | Emisión autorizada sin máximo fijo confirmada; criterios de emisiones posteriores, responsables y controles pendientes de decisión |
| Evidencia comercial y de seguridad | Emisor + revisores correspondientes | Declarar el piloto actual; no presentar sus transferencias como ventas, volumen de negociación, adopción o auditoría independiente |
| Revisión y presentación | Representante autorizado | Revisar datos y acuerdo, firmar y enviar; después conservar la confirmación que Coinbase proporcione |

Feria desarrolla un token para **pagos entre usuarios y comercios**. La identidad elegida es **MX$**. El producto cuenta con pruebas de transferencias en Base Sepolia y un piloto en Base Mainnet con 1,000 MX$ emitidos. El 5 de diciembre de 2026 se confirmó la transferencia de 100 MX$ desde tesorería a la cuenta autorizada de Coinbase Wallet: el corte posterior mostró 900 MX$ en tesorería y 100 MX$ en la cuenta receptora. Administración y la conexión de Coinbase Wallet consultan Mainnet; la distribución comercial, la aceptación por comercios y el listado en Coinbase siguen pendientes.

El promotor confirmó el 2 de diciembre de 2026 que la primera etapa será un token de precio variable, sin respaldo en reservas de pesos y sin derecho de canje garantizado a una tasa de 1 MX$ = 1 MXN. El 3 de diciembre eligió permitir nuevas emisiones sin un tope económico predefinido, sustituyendo su elección anterior de un máximo por definir, y fijó una primera emisión de 1,000 MX$ para Base Mainnet. La distribución comercial, la custodia y los responsables y criterios de emisiones posteriores aún deben aprobarse. No existe todavía un precio de mercado verificable ni un lanzamiento comercial.

## Estado del proyecto

| Elemento | Estado al preparar este borrador |
| --- | --- |
| Identidad activa del software | MX$: aplicación móvil, API, Administración y herramientas de emisión y despliegue; identificadores técnicos `mxDollar` / `mx-dollar` |
| Utilidad prevista | Pagos entre usuarios y comercios |
| Red del prototipo | Base Sepolia, identificador 84532 |
| Red activa del piloto | Base Mainnet, identificador 8453; saldos e historial separados de Sepolia |
| Contrato MXNT archivado en Base Sepolia | `0x467f85f4210b285f27a00f82a6d7d4f88770656d` |
| Identidad de ese contrato | Feria MXNT Testnet; símbolo MXNT; 6 decimales |
| Suministro de prueba | 1,100 MXNT en el último corte confirmado del 2 de diciembre de 2026 |
| Distribución de prueba | 500 en tesorería, 500 en la billetera de Denisse y 100 en MXNT Demo |
| Evidencia de transferencia externa | [Transferencia de 100 MXNT confirmada](https://sepolia.basescan.org/tx/0xd07df570beb3e5dc30004af124110d9ca4d5066cc2526d54a0a273cb1804bff5), bloque 66471768 |
| Contrato MX$ de pruebas | `0x6a60c399346efc2347325883d11f02545a923652`, desplegado en Base Sepolia en el bloque 66481860 |
| Evidencia del despliegue | [Transacción confirmada de creación de MX$](https://sepolia.basescan.org/tx/0xe219a206f71fdf241780a40a5f0f188cd41404fa95674cf724a35698cc2e7c4a); bytecode, administrador, símbolo y decimales verificados |
| Identidad y estado de MX$ en Base Sepolia | Feria MX$ Testnet; símbolo MX$; 6 decimales; suministro de 1,000 MX$, con 900 en tesorería y 100 en Coinbase Wallet, comprobado el 2 de diciembre de 2026 en el bloque 66560318; permiso de emisión habilitado; token activo |
| Primera emisión de MX$ en Base Sepolia | [Emisión confirmada de 1,000 MX$ a tesorería](https://sepolia.basescan.org/tx/0xadffb0b2de6ba450d82a730bca51074fdce1d8975cbebbebc326a08741081a74), bloque 66484912; distribución a clientes pendiente |
| Verificación automática de la migración | 77 pruebas Laravel, 145 JavaScript, 36 Solidity y 9 de activos móviles aprobadas; compilación web, TypeScript, lint y formato PHP verificados |
| Piloto en red principal | Feria MX$, símbolo MX$, seis decimales; contrato `0x467F85F4210B285F27A00F82A6d7d4f88770656D` en Base Mainnet; primera emisión de 1,000 MX$ confirmada el 4 de diciembre de 2026 en el bloque 66071053, con suministro y saldo de tesorería de 1,000 MX$ en ese corte |
| Saldos del piloto Mainnet | Corte actualizado del 5 de diciembre de 2026, 23:24:34 UTC, bloque 66613478: suministro 1,000 MX$, tesorería 900 MX$ y Coinbase Wallet 100 MX$; no son saldos Sepolia, importes en pesos ni evidencia de circulación comercial |
| Auditoría independiente | Pendiente; las pruebas automatizadas no la sustituyen |
| Precio, capitalización y volumen comercial | No establecidos; las transferencias de prueba no son volumen de negociación |
| Usuarios o comercios comerciales verificados | Pendientes de medir; las cuentas de demo no demuestran adopción |
| Modelo económico aprobado | Token para pagos de precio variable; sin respaldo 1 a 1, paridad ni canje garantizado por pesos |
| Reservas y canje por pesos | Los registros simulados previos se conservan como archivo de consulta; no representan reservas bancarias, pagos reales ni obligaciones de canje |
| Conexión de Coinbase Wallet en Base Sepolia | SDK oficial 2.6.0 instalado con autorización; conexión real completada por el promotor y verificada en la pantalla local el 2 de diciembre de 2026: Base Sepolia, cuenta `0xc6a9ee6d58b6f3b9f7c01af2f0afa9249ac60b9a`; saldo receptor de 100 MX$ comprobado en la red tras el envío |
| Recepción de MX$ en Coinbase Wallet en Base Sepolia | [Transferencia confirmada de 100 MX$](https://sepolia.basescan.org/tx/0x4e6914a118c14b8ac49de2645b32e2e5d3398d91c033d215b578e833f6e10fed), bloque 66560073, recibo exitoso y evento `Transfer` del contrato MX$ verificados; prueba sin valor monetario |
| Conexión de Coinbase Wallet en Mainnet | Comprobada el 4 de diciembre de 2026 desde Feria con la cuenta `0xc6a9ee6d58b6f3b9f7c01af2f0afa9249ac60b9a`, red 8453 y contrato Mainnet; saldo inicial consultado 0 MX$ antes del envío del día siguiente. Los 100 MX$ de Sepolia permanecen separados |
| Recepción de MX$ en Coinbase Wallet en Mainnet | [Transferencia confirmada de 100 MX$](https://basescan.org/tx/0x6a679d6d3ddd7cad352825602c1b29dfd8188d58e205cc525e66d0bc4049a099), bloque 66480783, 5 de diciembre de 2026; recibo exitoso, ejecución delegada y evento `Transfer` del contrato Mainnet verificados |

La identidad del contrato anterior está fijada en su constructor y no hay una función para cambiar su nombre o símbolo. El software utiliza ahora exclusivamente el contrato MX$ configurado, cuyo bytecode se comprobó contra la compilación local; la verificación pública de fuentes sigue pendiente. Los movimientos de MXNT se conservan en un archivo separado de consulta y sus saldos no se convierten automáticamente en MX$. Una distribución equivalente de prueba requerirá operaciones nuevas y confirmadas en el nuevo contrato. No existe una conversión automática entre Base Sepolia y una red principal.

La ficha técnica del piloto Mainnet se sustenta en `resources/contracts/src/MXDollar.sol`, `config/mx-dollar.php` y las transacciones de despliegue y emisión identificadas más abajo. `resources/contracts/src/MXDollarTestnet.sol` corresponde al prototipo MX$ en Base Sepolia; `resources/contracts/src/MXNTTestnet.sol` conserva la identidad del prototipo anterior. Sus transacciones y saldos históricos permanecen asociados a cada red y contrato. Las pruebas automatizadas no constituyen una auditoría independiente ni acreditan circulación comercial de MX$. Los saldos deberán actualizarse antes de cualquier presentación externa.

## Activación histórica del prototipo MX$ en Base Sepolia

1. **Completado:** despliegue de `MXDollarTestnet` en Base Sepolia, confirmado por el usuario en MetaMask, con suministro inicial cero.
2. **Completado:** verificación del contrato y configuración inicial de Sepolia. Historial sincronizado y saldo cero de Denisse comprobado contra ese contrato. Tras activar Mainnet, la configuración Sepolia se conserva en variables propias.
3. **Emisión y primera distribución completadas:** permiso habilitado y 1,000 MX$ emitidos a tesorería; 100 MX$ enviados a la Coinbase Wallet conectada, con 900 restantes en tesorería. La distribución a clientes de Feria sigue pendiente; cada envío será una operación separada y confirmada en la red.
4. Comprobar los saldos de MX$ en Administración y la app móvil. Los registros y las operaciones pendientes del contrato anterior permanecen aislados.

Las billeteras pueden conservar sus direcciones públicas; cada contrato ERC-20 mantiene sus propios saldos. Reutilizar una dirección no mueve los tokens antiguos ni convierte su saldo. Esta preparación corresponde a pruebas, no a un lanzamiento en producción.

## Piloto Base Mainnet

**Preparación local completada el 3 de diciembre de 2026.** El contrato `resources/contracts/src/MXDollar.sol`, desplegado al día siguiente, utiliza el nombre Feria MX$, símbolo MX$ y seis decimales. Admite nuevas emisiones por un rol autorizado sin un tope económico predefinido. Su constructor parte de suministro cero; el piloto separa la creación del contrato, la habilitación del emisor y la emisión inicial de 1,000 MX$ a la tesorería `0x51b2F492dd67862b6A206e71c0B787FeeA4cb933`. Los tres pasos están confirmados en las transacciones identificadas a continuación. El permiso de pausa también es separado y no se asigna automáticamente. El cambio de administrador incorpora un plazo inicial de un día; ese plazo no retrasa las emisiones del emisor autorizado.

Administración enlaza a `resources/contracts/web/mainnet.html`. Su configuración, artefacto y registro de operaciones corresponden a Base Mainnet (8453) y permanecen separados de Sepolia. La pantalla comprueba cuenta, red, código, metadatos y recibos; bloquea operaciones duplicadas o pendientes y exige recuperar una operación de resultado incierto antes de continuar. El historial evita repetir el paso de emisión inicial incluso después de una quema total. Esto no limita las emisiones futuras que un emisor autorizado pueda realizar mediante otras operaciones.

**Validación anterior al despliegue:** 278 pruebas JavaScript del módulo aprobadas, incluidas 87 del piloto Mainnet; 17 pruebas Solidity del contrato aprobadas, con pruebas generativas de conservación de saldos. La prueba Laravel del acceso desde Administración pasó con seis aserciones; compilación web y formato PHP correctos. En ese momento, la revisión visual de la pantalla comprobó Base Mainnet, el plan de 1,000 MX$, suministro aún no disponible y saldo de gas de 0 ETH leído de la red. Se reprodujo un desfase del RPC público que devolvía «block not found» para un bloque recién anunciado: dos reintentos limitados de la misma lectura y bloque recuperan ese caso, sin repetir firmas ni envíos. Tres consultas reales se recuperaron al primer reintento. Estas verificaciones no equivalen a una auditoría independiente.

**Fondeo comprobado el 4 de diciembre de 2026:** el promotor compartió el envío desde Coinbase de 0.00320474 ETH por la red Base a la tesorería indicada. La consulta pública confirmó la red 8453 y ese saldo exacto; la pantalla local también lo mostró tras actualizar. Esta comprobación acredita el saldo disponible, sin atribuirle un hash de ingreso que todavía no se ha registrado.

**Despliegue confirmado el 4 de diciembre de 2026:** contrato `0x467F85F4210B285F27A00F82A6d7d4f88770656D` en Base Mainnet (8453), bloque 65999109, [transacción de creación](https://basescan.org/tx/0x1a471120c935720e7ca3b6f7308d110bf80fc1c99e8533e00d1367f7119bfb6e). Se verificaron recibo exitoso, administrador, datos de creación y coincidencia del código publicado con el artefacto compilado; esto no implica verificación del código fuente en el explorador ni auditoría independiente. La lectura del bloque 65999443 confirmó nombre Feria MX$, símbolo MX$, seis decimales, suministro y saldo de tesorería de 0 MX$, sin permisos de emisión ni pausa asignados en ese momento.

**Emisor habilitado el 4 de diciembre de 2026:** [transacción confirmada](https://basescan.org/tx/0x0d1dd89efb23df9ee8ab52ee7e300a3dc8757250c9b440139d1e99fdab395a08), bloque 66002703. Se verificó el evento `RoleGranted` del contrato MX$ para `MINTER_ROLE` a la tesorería, con la cuenta administradora como autorizante. La lectura del bloque 66002906 confirmó el permiso activo, el mismo código publicado y suministro y saldo de tesorería de 0 MX$ en ese momento.

**Emisión inicial confirmada el 4 de diciembre de 2026:** tras la firma del promotor, la [transacción de emisión de 1,000 MX$](https://basescan.org/tx/0x34136ba282e751ef6cdede45a0e06481753476931b758ede1bf4a922124fb750) obtuvo recibo exitoso en Base Mainnet, bloque canónico 66071053. Se verificó la ejecución delegada y un evento `Transfer` del contrato exacto desde la dirección cero a la tesorería por `1000000000` unidades. En ese mismo bloque, el suministro total y el saldo de tesorería fueron de 1,000 MX$; el código coincidió con el artefacto compilado, con seis decimales, administrador correcto, permiso de emisión activo y token sin pausa. Feria mostró «Emitir 1,000 MX$ · Completada» y «Operación confirmada». En ese corte toda la emisión permanecía en tesorería; la transferencia posterior a Coinbase Wallet se documenta por separado. La emisión no establece precio, liquidez ni distribución comercial.

La dirección hexadecimal coincide con la del contrato histórico MXNT de Sepolia porque el administrador utilizó el mismo número de transacción de creación en dos redes distintas. La identidad se determina por red y dirección; no comparten suministro ni saldos. Se corrigió la validación del piloto para admitir esta dirección en Mainnet conservando la comprobación de red, código y recibos; 97 pruebas específicas aprobaron esa corrección.

**Integración Mainnet activada el 4 de diciembre de 2026:** `MX_DOLLAR_CHAIN_ID=8453` selecciona el contrato real para Administración y la pantalla de Coinbase Wallet. La configuración Sepolia se conserva con variables propias; los índices de historial Mainnet tienen tablas separadas. La sincronización local confirmó una emisión de 1,000 MX$ en el bloque 66071053 y ninguna quema. Administración mostró 1,000 de suministro, 1,000 en tesorería y 0 fuera de tesorería. La cuenta de Coinbase Wallet se conectó mediante el SDK, seleccionó Base Mainnet y mostró 0 MX$ del contrato real. Esta etapa no envió tokens ni solicitó aprobaciones de gasto.

Las billeteras de clientes creadas para Sepolia permanecen como registros de prueba: no se reutilizan como custodia real ni se convierten sus saldos. La app móvil admite la identidad Mainnet y conserva MX$ en «Todos mis activos», con saldo desconocido y QR deshabilitado cuando falta una dirección real. La habilitación de billeteras de clientes y su distribución Mainnet siguen pendientes. Validación de esta integración: suite JavaScript completa aprobada, 62 pruebas PHP con 437 aserciones, 11 pruebas de activos móviles, TypeScript, lint, compilación web y formato PHP correctos. La revisión visual verificó Administración y Coinbase Wallet desde Feria; no acredita aún la visualización en la app móvil de Coinbase ni un listado comercial.

**Primera transferencia a Coinbase Wallet en Base Mainnet confirmada el 5 de diciembre de 2026:** la [transacción 0x6a679d6d3ddd7cad352825602c1b29dfd8188d58e205cc525e66d0bc4049a099](https://basescan.org/tx/0x6a679d6d3ddd7cad352825602c1b29dfd8188d58e205cc525e66d0bc4049a099) obtuvo recibo exitoso (`0x1`) en el bloque 66480783, a las 10:02:12 de Ciudad de México (16:02:12 UTC). Se verificaron la red 8453, el bloque canónico, el código publicado y una ejecución delegada única sobre el contrato `0x467F85F4210B285F27A00F82A6d7d4f88770656D`, con el evento `DelegationRedeemed` correspondiente. El evento `Transfer` acredita el envío de `100000000` unidades —100 MX$ con seis decimales— desde la tesorería `0x51b2F492dd67862b6A206e71c0B787FeeA4cb933` a la cuenta autorizada de Coinbase Wallet `0xc6a9ee6d58b6f3b9f7c01af2f0afa9249ac60b9a`.

**Corte posterior conjunto:** en el bloque 66481312, a las 10:03:58 de Ciudad de México, las consultas al mismo contrato mostraron suministro de 1,000 MX$, tesorería de 900 MX$ y saldo receptor de 100 MX$. El hash canónico del bloque fue `0x45a410907769e8fb59a6e2d61602a1f5b0f699a3800d7e1f06e05cdad48e26a7`. El historial local se sincronizó hasta el bloque 66481286, con 1,000 MX$ emitidos y ninguna quema. La transferencia conserva el suministro y acredita recepción en esa dirección de autocustodia; no acredita venta, precio de mercado, visualización en la app móvil ni listado o depósitos admitidos en Coinbase Exchange.

**Corte actualizado para preparar la candidatura:** el 5 de diciembre de 2026 a las 23:24:34 UTC, bloque 66613478 de Base Mainnet, se comprobaron suministro de 1,000 MX$, saldo de tesorería de 900 MX$ y saldo de la cuenta Coinbase Wallet de 100 MX$. El token estaba sin pausa; el administrador era `0x51b2F492dd67862b6A206e71c0B787FeeA4cb933`, con permiso de emisión y sin permiso de pausa para esa cuenta. El retraso administrativo era de 86,400 segundos, sin cambio de administrador ni de retraso pendiente. Esta consulta no enumeró todos los posibles titulares de roles. La tesorería y la cuenta Coinbase Wallet corresponden al promotor: las dos direcciones y los 100 MX$ fuera de tesorería no prueban clientes independientes, libre circulación comercial ni volumen de negociación.

**Visualización en Coinbase Wallet móvil pendiente, 5 de diciembre de 2026:** la captura del promotor confirmó que Feria consulta y muestra 100 MX$ de la cuenta receptora en Base Mainnet. La solicitud para agregar el activo desde la conexión Coinbase Wallet · Passkey devolvió el diagnóstico exacto `Unsupported method: wallet_watchAsset`. Feria sustituyó esa acción para Passkey por ayuda local, sin repetir una solicitud incompatible; las extensiones compatibles conservan la solicitud estándar. Las 59 pruebas del cliente y la interfaz de billeteras aprobaron la corrección. Esto acredita la consulta desde Feria y el manejo de la incompatibilidad, no que la aplicación móvil de Coinbase muestre el activo.

El promotor no encontró las opciones de activos ocultos indicadas en las guías. En las capturas del asistente del centro de ayuda de Coinbase, ese canal respondió que no podía escalar la solicitud ni generar un número de caso para visibilidad individual, y describió una detección automática mediante fuentes externas sin ofrecer un proceso de incorporación manual. Se registra como respuesta de ese canal, no como confirmación independiente de todas las políticas de Coinbase ni identificación de sus proveedores de datos. No hay número de reporte ni compromiso de incorporación. La documentación pública consultada no ofrece una garantía de que verificar el código, publicar metadatos, crear liquidez o figurar en un catálogo externo haga aparecer MX$ en esa versión móvil. La [solicitud de listado comercial](https://www.coinbase.com/issuers/listing) es un proceso distinto.

**Preparación de verificación pública del código, 5 de diciembre de 2026:** se generaron `resources/contracts/mx-dollar-mainnet.standard-input.json`, `resources/contracts/mx-dollar-mainnet.constructor-arguments.txt` y `resources/contracts/mx-dollar-mainnet.verification.json`. La recompilación offline de las 19 fuentes con Solidity `0.8.30+commit.73712a01`, optimización de 200 ejecuciones y EVM Cancun reprodujo exactamente ABI, bytecode de creación y código de ejecución. En Base Mainnet, bloque 66609018, el código coincidió y los datos de la transacción de despliegue correspondieron al bytecode más el constructor esperado. El contrato de compilación es `project/src/MXDollar.sol:MXDollar`. Los archivos están preparados; no se ha enviado esta verificación ni publicado la ficha del token. [BaseScan requiere verificar el código antes de actualizar la información del token](https://info.basescan.org/how-to-verify-contracts/); este trámite aporta transparencia y no garantiza detección en Coinbase Wallet.

**Lectura del historial:** tras el despliegue, el RPC público de Base devolvió HTTP 429 para `eth_getLogs`, incluso en una consulta aislada de un solo bloque. El piloto consulta únicamente esos eventos en el [endpoint Base de PublicNode](https://base.publicnode.com/), comprobando la cadena 8453 y que el bloque final de cada rango coincida en número y hash con el RPC principal. Los recibos, el código y los saldos siguen consultándose en Base; un fallo de historial no se interpreta como ausencia de emisiones. Las firmas y los envíos permanecen en MetaMask. Para una operación comercial sigue pendiente infraestructura RPC dedicada: [Base advierte que su endpoint público tiene límites y no es adecuado para aplicaciones de producción](https://docs.base.org/get-started/connect-to-base).

La corrección del 4 de diciembre aprobó 47 pruebas de interfaz y consultas, y 15 del servidor, incluida la separación de permisos de conexión respecto a Sepolia. Antes de habilitar al emisor y realizar la emisión inicial, la comprobación visual y una actualización real completa reconocieron el contrato confirmado y su suministro cero. Se conserva el despliegue existente; la corrección no creó otro contrato ni envió transacciones.

**Carga del piloto:** se detectó que el barrido de rangos de 200 bloques acumulaba cientos de solicitudes y dejaba la pantalla en «Consultando…». El barrido ahora utiliza rangos contiguos de hasta 5,000 bloques con los mismos controles de red, bloque y eventos. Una actualización real completa terminó en 5.5 segundos, frente a otra detenida a los 45 segundos sin completar el barrido anterior. Las lecturas de MetaMask tienen un límite de 25 segundos y las consultas de estado o recibos de 60 segundos; su cancelación descarta respuestas tardías y permite reintentar sin alterar operaciones pendientes. Las autorizaciones y firmas no tienen ese temporizador ni se reenvían automáticamente, y la interfaz distingue «Esperando MetaMask». La corrección aprobó 49 pruebas de sesión y 58 de interfaz, incluida la compatibilidad de los temporizadores con el navegador.

## Modelo económico aprobado sin reservas en pesos

Es técnicamente posible emitir un token sin respaldar cada unidad con un peso mexicano. Banco de México describe activos cuyo valor depende de la oferta y la demanda, sin un activo subyacente que los respalde uno a uno. Esa descripción general no constituye una autorización para la operación concreta de Feria. [Definición de activos virtuales de Banco de México](https://www.banxico.org.mx/sistemas-de-pago/1---que-es-un-activo-virtua.html).

Para MX$, el modelo aprobado tiene estas condiciones:

- El precio fluctúa y puede perder parte o todo su valor; no se promete conservar poder adquisitivo ni obtener rendimientos.
- No existe obligación de entregar un peso a cambio de cada token. No se presenta como stablecoin, depósito bancario, peso digital oficial o activo respaldado por el gobierno.
- No se implementa un mecanismo algorítmico que prometa mantener una paridad sin reservas.
- Los compradores necesitan una contraparte y liquidez para vender. Que el token sea transferible no garantiza que pueda convertirse inmediatamente en pesos.
- Una futura transición a reservas o canje fijo exigiría un nuevo diseño jurídico, operativo y técnico; no se anuncia como una garantía futura.

El símbolo **MX$** puede sugerir pesos o estabilidad a algunos usuarios. La comunicación y los comprobantes deben distinguir el token de MXN y mostrar expresamente el modelo de precio variable. La aceptación de `$` en el ticker comercial de Coinbase y otros proveedores está pendiente de validación; no se ha elegido un símbolo alternativo sin autorización del promotor.

## Diseño previsto de pagos

El alcance confirmado es permitir que una persona envíe tokens y que un comercio pueda aceptarlos. La liquidación en pesos, las conversiones y la aceptación por comercios todavía forman parte del desarrollo previsto.

Para un pago cotizado en pesos, Feria tendría que obtener una cotización verificable, mostrar su vigencia, el importe de tokens, las comisiones y quién asume la variación del precio. El comercio debe poder elegir si recibe tokens o si un proveedor autorizado realiza una conversión. Sin una fuente de precio y una contraparte de conversión operativas, la interfaz solo debe expresar cantidades de tokens.

Las comisiones de la red se pagan en el activo nativo correspondiente o mediante un patrocinador. MX$ no sustituye automáticamente al ETH utilizado por Base. La devolución de un pago requiere una nueva operación y una política acordada con el comercio.

## Presentación breve

**Español**

Feria desarrolla MX$ para pagos entre usuarios y comercios. El modelo aprobado es de precio variable, sin respaldo 1 a 1 ni canje garantizado por pesos. Mantiene un prototipo en Base Sepolia y un piloto en Base Mainnet con 1,000 MX$ emitidos: 900 en tesorería y 100 transferidos a la cuenta autorizada de Coinbase Wallet en el corte verificado del 5 de diciembre de 2026. La distribución comercial, la aceptación por comercios y el listado en Coinbase siguen pendientes.

**English**

Feria is developing MX$ for peer-to-peer and merchant payments. MX$ uses a variable-price model with no 1:1 reserves or guaranteed MXN redemption. It maintains a Base Sepolia prototype and a Base Mainnet pilot with 1,000 MX$ issued: 900 held by the treasury and 100 transferred to the authorized Coinbase Wallet account in the verified December 5, 2026 snapshot. Commercial distribution, merchant adoption and a Coinbase exchange listing remain pending.

## Información corporativa cotejada con el acta

**Fuente privada revisada el 5 de diciembre de 2026:** [testimonio constitutivo aportado por el promotor](<C:/Users/Admin/Downloads/334,814 CONSTITUCION PATRIOTIC DEFENSE SYSTEMS SA DE CV.pdf>). Las referencias siguientes corresponden a las páginas del PDF de 58 páginas. Se revisaron las páginas pertinentes visualmente, con OCR auxiliar; no se ha comprobado el documento contra un registro público ni se ha enviado a Coinbase.

| Dato | Información documentada | Referencia |
| --- | --- | --- |
| Denominación legal | PATRIOTIC DEFENSE SYSTEMS, SOCIEDAD ANÓNIMA DE CAPITAL VARIABLE; abreviatura S.A. DE C.V. | Página 1, artículo Primero |
| País y domicilio estatutario | México; Ciudad de México. El acta no permite completar por sí sola una dirección corporativa actual con calle, número y código postal | Página 8, artículos Tercero y Quinto |
| Escritura y libro | Escritura 334,814; libro 9,733 | Página 1 |
| Fecha de escritura | 18 de julio de 2024. La firma y autorización definitiva constan el 19 de julio de 2024; el segundo testimonio se expide el 24 de julio de 2024 | Páginas 1, 21 y 22; no confundir estas fechas con una fecha de inscripción registral |
| Notario autorizante | Claudio Juan Ramón Hernández de Rubín, titular de la Notaría 6 de Ciudad de México | Páginas 1 y 22 |
| Objeto social documentado | Seguridad y protección, ciberseguridad, software y electrónica, telecomunicaciones, infraestructura, equipos militares, hidrocarburos y energía, entre otras actividades comerciales y tecnológicas | Páginas 1–8, artículo Segundo |
| Administrador designado | Juan Áviles Romero, Administrador Único | Página 16, Transitorio Segundo, apartado I |
| Facultades descritas para el cargo | Pleitos y cobranzas, actos de administración y dominio, títulos de crédito, designación de directivos y otorgamiento/revocación de poderes, para realizar el objeto social. La Asamblea puede limitar o ampliar las facultades | Páginas 14–15, artículo Décimo Sexto |
| Otro apoderado nombrado | Juan Carlos Flores Moreno; poderes descritos en el Transitorio Segundo, apartado II. No sustituye automáticamente al firmante propuesto | Páginas 16–18 |
| Estructura accionaria inicial | Juan Áviles Romero: 99 acciones; Juan Carlos Flores Moreno: 1 acción; total 100. Es la distribución al constituirse, pendiente de actualización para identificar beneficiarios finales actuales | Página 16, Transitorio Primero |

**Campos del firmante preparados:** nombre `Juan`; apellidos `Áviles Romero`; cargo `Administrador Único` / `Sole Director`. El 5 de diciembre de 2026 el promotor confirmó que el nombramiento sigue vigente y que él firmará la solicitud. No se atribuye el cargo de CEO ni representación legal al titular del correo de contacto. La declaración del promotor se distingue de una verificación registral o documental actualizada.

**Alcance de la revisión:** el nombramiento de 2024 no acredita por sí solo su vigencia actual ni la ausencia de cambios posteriores; su continuidad fue confirmada por el promotor. El artículo Décimo Segundo, página 12, prevé la continuidad del cargo hasta un nuevo nombramiento y toma de posesión. No se identificó una modificación de nombramientos en los anexos aportados. Sigue pendiente respaldar la representación con la evidencia actual que corresponda, revisar la relación formal de la sociedad con Feria/MX$, el alcance del objeto social para el proyecto y la facultad para aceptar el acuerdo de Coinbase.

En el artículo Segundo no se identificó una referencia expresa a criptomonedas, blockchain, emisión de tokens, custodia de criptoactivos o servicios de pagos. La fracción VI, página 7, sí contempla préstamos y emisión de bonos, obligaciones, valores y títulos de crédito; esa redacción no menciona criptomonedas. La referencia al sector financiero/bancario en la página 3 aparece en actividades de telecomunicaciones. Estas son observaciones del texto, no una conclusión sobre su suficiencia jurídica: queda pendiente que el asesor corporativo evalúe su aplicación a Feria/MX$ y si corresponde alguna adecuación.

Los documentos de identidad, fechas de nacimiento, domicilios personales y constancias fiscales personales de los anexos no se reproducen en este borrador. No usar los domicilios o RFC de los socios como domicilio o RFC de la sociedad. El domicilio completo, RFC corporativo, inscripción registral, estructura de control actual y documentación que Coinbase solicite se completarán con evidencia corporativa correspondiente, mediante el canal oficial.

**Sitio oficial indicado por el promotor:** [mandaferia.com](https://mandaferia.com). Consulta pública del 5 de diciembre de 2026: HTTPS respondió HTTP 200; el documento inicial redirige mediante JavaScript a `/lander`, que carga una plantilla de estacionamiento (`parking-lander`). No se encontró en ese HTML una presentación de Feria/MX$, ficha del token ni documentación. El dominio está identificado, pero la publicación del contenido del proyecto sigue pendiente. Esta consulta no acredita titularidad del dominio ni acceso a su administración.

## Datos para la solicitud

La siguiente matriz prepara los campos visibles del [formulario oficial de Coinbase](https://www.coinbase.com/listings/apply), revisado el 5 de diciembre de 2026. La obligatoriedad y las opciones finales deben comprobarse al rellenarlo. Los datos personales y corporativos se entregarán mediante el canal oficial; este borrador no contiene documentos de identidad ni fechas de nacimiento.

| Dato solicitado | Respuesta propuesta o pendiente |
| --- | --- |
| Contacto y función | Correo indicado por el promotor: `guillermogherzig@hotmail.com`. Firmante confirmado por el promotor: Juan Áviles Romero, `Administrador Único` / `Sole Director`, con nombramiento en el acta; evidencia actual de representación pendiente. El correo no acredita representación |
| Nombre y ticker | Nombre: `Feria MX$`; símbolo: `MX$`. Conservar la identidad existente; la aceptación del formato comercial por Coinbase está pendiente |
| Tipo y contrato | ERC-20; Base Mainnet (8453), contrato `0x467F85F4210B285F27A00F82A6d7d4f88770656D`. No usar el contrato MX$ de Sepolia |
| Activo desplegado | Respuesta propuesta: Sí, porque existe en Mainnet; aclarar «Mainnet pilot» en la descripción. No equivale a lanzamiento comercial, mercado abierto ni adopción de comercios |
| Web y documentación pública | `https://mandaferia.com`, indicado por el promotor. El 5 de diciembre de 2026 respondió con una página de estacionamiento; contenido de Feria/MX$, documentación e icono públicos pendientes de publicación y revisión |
| Entidad emisora | Denominación cotejada con el acta: `PATRIOTIC DEFENSE SYSTEMS, S.A. DE C.V.`. Texto propuesto en inglés: `PATRIOTIC DEFENSE SYSTEMS, S.A. DE C.V., incorporated in Mexico.`; confirmar documentación corporativa actual y relación formal con Feria/MX$ |
| Utilidad y modelo | Pagos entre usuarios y comercios; precio variable, sin paridad ni canje garantizado por MXN |
| Equipo y beneficiarios finales | Accionistas iniciales identificados en el acta; estructura de control actual, equipo y beneficiarios finales pendientes de confirmación y documentación privada. No asumir que la estructura de 2024 sigue sin cambios |
| Mercado estadounidense | Pendiente de definición y revisión legal |
| Domicilio corporativo | Ciudad de México según artículo Tercero del acta; calle, número, código postal y acreditación del domicilio corporativo actual pendientes |
| Privilegios administrativos | Sí. El contrato permite emisión por rol sin máximo económico fijo, pausa/reanudación y administración de roles. El plazo de cambio de administrador es un día; no retrasa emisiones ni concesiones de roles. La quema de terceros requiere allowance; no hay confiscación arbitraria ni mecanismo de actualización en este contrato. Verificar titulares actuales antes de presentar |
| Categorías | Propuestas entre las opciones visibles: `Payment` y `Merchant Payment`, por la utilidad prevista. La aceptación comercial sigue en desarrollo; no categorizarlo como stablecoin |
| Icono | Pendiente de identidad visual y URL pública |
| Firma del acuerdo | Juan Áviles Romero, Administrador Único, confirmado como firmante por el promotor el 5 de diciembre de 2026. Pendientes evidencia de representación que corresponda, revisión del acuerdo y firma personal del representante. No se ha firmado ni enviado |

### Textos en inglés listos para revisar

**Utilidad, 200 caracteres de un máximo visible de 255:**

> Live: ERC-20 issuance and wallet transfers on Base Mainnet. Planned: peer-to-peer and merchant payments through Feria. MX$ has a variable-price model, with no 1:1 MXN backing or guaranteed redemption.

**Información adicional, 185 caracteres de un máximo visible de 255:**

> Mainnet pilot; initial supply 1,000 MX$. Authorized minting has no fixed cap; pause/admin roles exist. Independent audit, commercial merchant adoption and trading liquidity are pending.

Los importes son la emisión inicial documentada, no una cotización ni un suministro máximo. No se atribuye un valor de 1 peso a MX$. La política de suministro no se cambia para rellenar el formulario; cualquier cambio requiere una decisión independiente del emisor.

**Evidencia técnica preparada:** contrato [Base Mainnet](https://basescan.org/address/0x467F85F4210B285F27A00F82A6d7d4f88770656D), [emisión inicial](https://basescan.org/tx/0x34136ba282e751ef6cdede45a0e06481753476931b758ede1bf4a922124fb750) y [transferencia de 100 MX$](https://basescan.org/tx/0x6a679d6d3ddd7cad352825602c1b29dfd8188d58e205cc525e66d0bc4049a099). Los enlaces acreditan hechos en cadena, no una verificación pública de fuentes, auditoría, venta ni liquidez. Antes del envío se actualizarán los saldos y titulares de roles y se publicarán únicamente los materiales aprobados para divulgación.

## Preparación para la evaluación

### Conexión de billeteras y listado comercial

Son dos entregables distintos:

1. **Coinbase Wallet:** la conexión de autocustodia permite obtener la dirección que el usuario autorice y consultar el contrato MX$ de la red configurada. Actualmente el piloto utiliza Base Mainnet (8453); los registros de Base Sepolia se conservan por separado. La documentación actual recomienda el paquete `@base-org/account` para la integración. Su función Base Pay liquida USDC; no se utiliza para cobrar ni transferir MX$. Se utiliza la dirección devuelta por el proveedor, sin suponer equivalencia entre métodos de acceso. En la prueba del promotor sí coincidió con la dirección compartida anteriormente. [SDK oficial de Coinbase Wallet](https://docs.cdp.coinbase.com/coinbase-wallet/overview).
2. **Listado en Coinbase:** la compatibilidad ERC-20 no habilita depósitos, compra, venta o conversión en la cuenta de compraventa. La solicitud y la evaluación de Coinbase son independientes. No se enviarán tokens de prueba a direcciones de depósito de Coinbase Exchange. [Proceso de listado](https://www.coinbase.com/issuers/listing).

La versión móvil de Coinbase Wallet del promotor no mostró Base Sepolia en su interfaz. La conexión web mediante el SDK sí permitió verificar esa red y la cuenta autorizada; esto no demuestra que el selector de la aplicación móvil haya cambiado. La documentación actual de redes de Wallet no acredita que todas las variantes de inicio de sesión muestren testnets o permitan importar redes personalizadas. [Redes y activos admitidos en Wallet](https://help.coinbase.com/en/wallet/getting-started/what-types-of-crypto-does-wallet-support).

**Verificación del piloto Mainnet:** conectar voluntariamente la cuenta → verificar Base Mainnet (8453) y su contrato MX$ → consultar saldo y copiar la dirección → acordar el importe → revisar y confirmar el envío por separado en la billetera emisora → verificar recibo, evento de transferencia y saldo receptor. La conexión y la consulta no solicitan emisiones, transferencias ni aprobaciones de gasto. La prueba Sepolia completada se documenta como antecedente independiente.

La pantalla local es una herramienta de desarrollo. `127.0.0.1` no es una dirección accesible desde otro teléfono; una prueba móvil remota requiere un origen HTTPS aprobado y accesible. La conexión web, la consulta de saldo y la recepción de 100 MX$ están demostradas en Base Mainnet. El envío histórico de 100 MX$ descrito abajo corresponde a Base Sepolia y permanece separado. Queda pendiente comprobar la visualización de MX$ en la aplicación móvil de Coinbase; la recepción en cadena no demuestra por sí sola que esa interfaz muestre el token.

**Preparación local completada el 2 de diciembre de 2026:** Administración enlaza a `resources/contracts/web/wallet.html`. La pantalla descubre extensiones mediante EIP-6963 y solo solicita la conexión tras una acción del usuario; valida red, bytecode, símbolo, decimales y saldo de la cuenta autorizada. El saldo consultado corresponde al último bloque leído y no acredita liquidación final. El SDK `@base-org/account` 2.6.0 se instaló con autorización únicamente en `resources/contracts`, fijado en el archivo de dependencias y servido localmente; la telemetría opcional está desactivada. Un fallo de carga muestra un aviso y no se presenta como una conexión exitosa.

**Validación de esta etapa:** 188 pruebas JavaScript aprobadas, incluidas 25 del cliente de billeteras y 17 de la interfaz con proveedores simulados; 51 pruebas Laravel de Administración aprobadas. Compilación web, vistas Blade y formato PHP correctos. La revisión visual confirmó el contrato configurado, el estado sin conectar, el aviso cerrable y los archivos de reservas/canjes de solo consulta. El botón abrió el acceso oficial de Coinbase Wallet en `keys.coinbase.com` con el SDK 2.6.0. Tras el acceso completado por el promotor, la página mostró «Conectada», la cuenta indicada, red 84532, contrato MX$ `0x6a60c399346efc2347325883d11f02545a923652`, seis decimales y saldo inicial 0 MX$. La política de contenido permite únicamente los hashes de los estilos oficiales del SDK en esta pantalla. Esta consulta no constituye por sí sola una transferencia confirmada, un inicio de sesión de Feria mediante firma ni una auditoría.

**Primera recepción de MX$ en Base Sepolia confirmada el 2 de diciembre de 2026:** tras la firma del promotor, la transacción `0x4e6914a118c14b8ac49de2645b32e2e5d3398d91c033d215b578e833f6e10fed` obtuvo recibo exitoso (`0x1`) en el bloque 66560073. Se verificó el evento del contrato MX$ exacto: origen `0x51b2F492dd67862b6A206e71c0B787FeeA4cb933`, destino `0xc6a9ee6d58b6f3b9f7c01af2f0afa9249ac60b9a` e importe `100000000` unidades, equivalente a 100 MX$ con seis decimales. La transacción exterior usa un patrocinador; el origen y destino de los tokens se acreditan con el evento `Transfer`. La lectura conjunta en el bloque 66560318 confirmó 900 MX$ en tesorería, 100 MX$ en la cuenta receptora y 1,000 MX$ de suministro. Administración también mostró esos totales tras actualizar. Esta evidencia corresponde exclusivamente a Base Sepolia y no acredita listado, depósitos admitidos en Coinbase Exchange ni uso comercial.

**Dependencias pendientes de revisión antes de producción:** `npm audit` reportó ocho alertas altas derivadas de dos avisos sobre `ws@8.21.0` y `zod@3.25.76`. La revisión local del bundle de navegador y su mapa de fuentes no encontró esas bibliotecas en el archivo servido; el servidor de esta pantalla tampoco las importa. Esto limita la exposición identificada en la demo y no certifica la seguridad de todas las herramientas del repositorio. Quedan pendientes actualizaciones compatibles y pruebas; no se aplicaron cambios forzados de versión. [Aviso de ws](https://github.com/advisories/GHSA-37g9-w4hg-h9qr), [aviso de Zod](https://github.com/advisories/GHSA-mrhx-c7xc-m3w5).

Coinbase examina seguridad, cumplimiento y aspectos legales; también considera demanda, distribución y liquidez. Su página incluye ERC-20 en Base entre los tipos que puede integrar, pero la compatibilidad técnica no garantiza el listado. La decisión y disponibilidad por región corresponden a Coinbase. [Proceso de listado](https://www.coinbase.com/issuers/listing).

La siguiente lista es el plan de preparación de Feria, no una promesa de aprobación ni un conjunto de requisitos idéntico para todos los proyectos:

| Entregable | Situación | Criterio para completarlo |
| --- | --- | --- |
| Identidad y propósito | Parcial | Confirmar ticker comercial y diferenciar MX$ de MXN |
| Política económica | Parcial | Modelo sin paridad, nuevas emisiones sin tope económico predefinido y primera emisión de 1,000 MX$ confirmados; faltan distribución comercial, responsables y criterios de emisiones posteriores |
| Entidad y responsables | Parcial | PATRIOTIC DEFENSE SYSTEMS, S.A. DE C.V., México y nombramiento de Juan Áviles Romero cotejados con el acta; continuidad y firma confirmadas por el promotor. Faltan evidencia corporativa actual, relación con Feria/MX$ y beneficiarios finales actuales |
| Descripción funcional | Parcial | Separar lo demostrado, lo comprometido para lanzamiento y lo futuro |
| Contrato en red principal | Piloto desplegado, emisión y primera transferencia confirmadas | Código comprobado, 1,000 MX$ emitidos y 100 MX$ recibidos en la cuenta autorizada de Coinbase Wallet; revisión independiente y activación comercial pendientes |
| Seguridad | Parcial | Pruebas, auditoría independiente y resolución de hallazgos |
| Administración del token | Pendiente para producción | Gestión de claves, varias firmas y procedimiento de incidentes |
| Cumplimiento | Pendiente | Dictamen sobre operaciones, jurisdicciones y obligaciones aplicables |
| Uso comercial | Pendiente | Piloto con métricas verificables y consentimiento de comercios |
| Liquidez | Pendiente | Contrapartes, capital y políticas documentadas sin volumen artificial |
| Documentación pública | Pendiente | Publicar en mandaferia.com la ficha técnica, riesgos, condiciones, documentación y contacto verificable |
| Solicitud de Coinbase | No enviada | Completar datos, revisar exactitud y autorizar firma y envío |

Coinbase advierte que los poderes concentrados en una sola persona y los privilegios amplios pueden dificultar la custodia segura. Feria debe explicar quién puede emitir o pausar y cómo se aprueba cada acción. La emisión sin un tope económico predefinido es la elección del promotor, no una garantía de aceptación por Coinbase; siguen pendientes los responsables, criterios y controles de emisión para publicar una política monetaria completa. [Criterios sobre privilegios y seguridad](https://www.coinbase.com/issuers/listing).

## Decisiones económicas y de control pendientes

1. **Suministro:** el promotor eligió nuevas emisiones sin un tope económico predefinido el 3 de diciembre de 2026 y una primera emisión de 1,000 MX$ para Base Mainnet, confirmada el 4 de diciembre. La emisión sigue requiriendo un rol autorizado y no es pública ni automática. El calendario y los criterios de emisiones posteriores siguen pendientes. El tipo numérico del contrato mantiene su límite técnico; no se presenta el suministro como matemáticamente infinito. Las nuevas emisiones aumentan el suministro y pueden diluir la participación de los tenedores; no crean respaldo, precio ni liquidez por sí solas. El contrato desplegado comenzó con suministro cero y la primera emisión fue una operación posterior, expresamente revisada y firmada.
2. **Distribución:** definir asignaciones al equipo, tesorería, usuarios y comercios, con bloqueos y calendarios cuando correspondan. Los 1,000 MX$ de prueba y los 1,100 MXNT históricos son contratos distintos; ninguno fija la asignación comercial.
3. **Emisión:** decidir quién propone, revisa y autoriza; establecer límites por operación y periodo, trazabilidad y publicación de cambios.
4. **Quema:** determinar su propósito y quién puede ejecutarla. Quemar tokens no paga pesos ni garantiza que suba el precio.
5. **Claves:** proponer varias firmas con responsables independientes, equipos protegidos, recuperación y separación entre pruebas y producción. El número de firmantes está pendiente.
6. **Custodia:** definir si Feria custodiará activos de clientes, si utilizará un proveedor o si el usuario mantendrá el control; documentar las consecuencias de cada opción.
7. **Comercios y liquidez:** decidir aceptación voluntaria, conversiones, comisiones, devoluciones y proveedores. No se han contratado creadores de mercado ni reservado capital de liquidez.
8. **Financiación:** documentar origen de recursos, ventas o rondas, si llegan a existir. No se han definido derechos económicos, participación en utilidades ni promesas de rentabilidad del token.

## Revisión jurídica y operativa

Operar sin reservas 1 a 1 no elimina las obligaciones que puedan surgir por emitir, comercializar, custodiar o transferir activos. El SAT incluye a proveedores de activos virtuales dentro de su información sobre actividades vulnerables y señala obligaciones para quienes realizan actividades comprendidas en ese régimen. La aplicabilidad exacta a Feria debe determinarse según sus operaciones y la normativa vigente. [SAT sobre actividades vulnerables](https://www.sat.gob.mx/minisitio/ActividadesVulnerables/index.html).

El asesoramiento de lanzamiento debe cubrir México y cualquier mercado adicional: clasificación del token y sus derechos, oferta o venta, custodia, identificación de clientes y comercios, prevención de lavado, impuestos, protección de datos y condiciones de uso. La revisión estadounidense se activa antes de decidir acceso o promoción en ese mercado. La etiqueta «token de pagos» no sustituye esa evaluación.

## Orden de ejecución

1. Completar domicilio y documentación corporativa actual de PATRIOTIC DEFENSE SYSTEMS, S.A. DE C.V., respaldo de representación de Juan Áviles Romero, beneficiarios finales y relación con Feria/MX$ en la matriz de solicitud. El promotor ya confirmó la continuidad del cargo y quién firmará.
2. Publicar la ficha técnica y la documentación del proyecto en mandaferia.com; verificar el código del contrato existente en el explorador con los archivos preparados. Mantener separadas la evidencia Mainnet y la historia de Sepolia.
3. Completar la política de emisión y distribución, controles de claves y revisión jurídica; documentar honestamente el estado de auditoría, comercios, mercado y liquidez. Distinguir pendientes de preparación de los requisitos que Coinbase confirme durante su evaluación.
4. Revisar cada campo contra la evidencia, actualizar los datos de cadena y comprobar los enlaces públicos; resolver la validación del símbolo `MX$` sin sustituirlo silenciosamente.
5. Presentar el formulario con el representante autorizado después de revisar y firmar el acuerdo. Guardar la confirmación o identificador que el canal de emisores proporcione; no reutilizar el chat de soporte como solicitud de listado.
6. Responder a las observaciones de Coinbase y continuar el desarrollo y la validación del producto. La cotización comercial depende de la aprobación y de las condiciones operativas que Coinbase establezca.

**Formulario y proceso de listado oficiales revisados el 5 de diciembre de 2026.** Los enlaces y condiciones deben comprobarse nuevamente al presentar la solicitud. Las referencias jurídicas previas requieren revisión especializada vigente. Este borrador no acredita un listado, una aprobación regulatoria, una auditoría externa ni una relación comercial con Coinbase.
