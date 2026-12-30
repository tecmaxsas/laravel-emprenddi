# Eventos RADIAN

Guía de cómo funcionan en el sistema los eventos RADIAN sobre las facturas de
compra traídas de la DIAN.

**Dónde está:** Compras → **Facturas de compra DIAN** → en la fila de un
documento, acción **Evento RADIAN**.

---

## 1. Qué es RADIAN y por qué hay que tener cuidado

RADIAN es el registro de la DIAN donde las facturas electrónicas **a crédito**
se convierten en **títulos valor**: documentos que el proveedor puede vender,
endosar o dar en garantía a un tercero (típicamente una entidad de factoring).

La factura sola no basta. Para que sea título valor, el **adquiriente** —el que
recibe la factura, o sea nosotros cuando compramos— tiene que registrar ante la
DIAN una cadena de eventos. Mientras esa cadena no esté completa, la factura es
solo una cuenta por pagar.

Por eso esto no es un trámite administrativo cualquiera. **Dos de los cinco
eventos tienen consecuencias que no se deshacen:**

- La **aceptación expresa (033)** convierte la factura en título valor
  negociable. El proveedor queda habilitado para venderla.
- El **rechazo (031)** es **irreversible**: esa factura no podrá ser título
  valor nunca. El proveedor tendrá que anularla con una nota crédito y emitir
  una nueva.

El sistema está construido alrededor de esa asimetría: valida todo lo que puede
antes de enviar, no da nada por registrado hasta que la DIAN lo confirma, y
guarda cada intento.

---

## 2. Los cinco eventos

| Código DIAN | Evento | Qué hace de verdad |
|---|---|---|
| **030** | Acuse de recibo de la factura | Confirma ante la DIAN que recibiste la factura. Es el primer paso y **no compromete nada**. |
| **031** | Rechazo / reclamo | ⚠️ **Irreversible.** La factura deja de poder ser título valor. Exige indicar el motivo. |
| **032** | Recibo del bien o servicio | Confirma que recibiste la mercancía o el servicio. Hace falta antes de aceptar. |
| **033** | Aceptación expresa | ⚠️ Convierte la factura en **título valor negociable**. |
| **034** | Aceptación tácita | La registra **la DIAN sola** a los 3 días hábiles del 032 si nadie aceptó ni rechazó. No se envía a mano. |

En la pantalla solo aparecen cuatro: **030, 032, 033 y 031**. El 034 no está
porque no se envía — lo pone la DIAN por silencio del adquiriente.

Debajo del selector, el sistema muestra el efecto del evento que elegiste.
Está puesto ahí a propósito: es la diferencia entre decidir y pulsar a ciegas.

---

## 3. El orden es obligatorio

```
030  acuse de recibo
 │
 ├──► 032  recibo del bien ──► 033  aceptación expresa   → título valor
 │                         └─► (034 automática a los 3 días hábiles)
 │
 └──► 031  rechazo                                        → nunca será título valor
```

La DIAN **rechaza** la aceptación expresa si no están registrados antes el 030
y el 032. El sistema lo comprueba **antes de gastar un envío** y te dice qué
falta con nombre y código:

> La DIAN exige registrar antes: 032 (Recibo del bien o servicio). Sin eso
> rechaza 033 — Aceptación expresa.

Es más útil que mandarlo y tener que traducir después el código de una regla.

---

## 4. Antes de poder usarlo

Tres condiciones, y si falta alguna el sistema lo dice:

1. **La empresa tiene que estar registrada en la DIAN** (facturación
   electrónica configurada y con token). Sin eso la pantalla «Facturas de
   compra DIAN» ni siquiera aparece en el menú — no sería más que una promesa
   que no se cumple.
2. **El documento tiene que tener CUFE.** Es con lo que la DIAN identifica de
   qué factura se habla. Un documento extraído sin CUFE no admite eventos.
3. **El usuario necesita el permiso `purchases.post`** (contabilizar compras).
   Ver los documentos solo requiere `purchases.view`; registrar un evento
   RADIAN compromete a la empresa frente a un tercero, así que pide el permiso
   más alto de compras.

Y una condición que no depende de nosotros: **la factura tiene que ser a
crédito**. Si es de contado, la DIAN rechaza el evento con la regla **LGC62**.
La pantalla lo advierte arriba, pero no lo puede impedir: el sistema no siempre
sabe la forma de pago hasta que la DIAN responde.

---

## 5. Cómo se usa

1. Compras → **Facturas de compra DIAN**.
2. Si no has traído nada, primero **Extraer de la DIAN** con el enlace
   `User/AuthToken` del portal y el rango de fechas.
3. En la fila de la factura, **Evento RADIAN**.
4. Arriba del formulario, **«Ya registrados ante la DIAN»** te dice en qué
   punto de la cadena va esa factura.
5. Elige el evento. Lee el efecto que aparece debajo.
6. Si es un rechazo, elige el **motivo**: bienes no recibidos, servicio no
   prestado, no se reconoce la operación, o discrepancia en precio, cantidad o
   calidad. Es lo que la DIAN le informa al proveedor.
7. Opcional: **avisarle al proveedor por correo**. Por defecto va apagado.
8. **Registrar ante la DIAN**.

El resultado sale en una notificación que **no se cierra sola**, con el CUDE si
quedó aceptado o con el motivo si la DIAN lo rechazó.

---

## 6. Qué comprueba el sistema antes de enviar

En orden, y cada una corta el envío con un mensaje propio:

| Comprobación | Por qué |
|---|---|
| El evento existe | — |
| El documento tiene CUFE | Sin él la DIAN no sabe de qué factura se habla |
| Un rechazo trae motivo | Es lo que la DIAN le informa al proveedor |
| Están los eventos previos | La DIAN rechazaría el 033 sin el 030 y el 032 |
| Ese evento no está ya registrado | Evita un duplicado que la DIAN rechazaría |
| La empresa tiene la DIAN configurada | Sin token no hay con qué enviar |

---

## 7. Cómo se lee la respuesta (y por qué no basta con «éxito»)

Aquí hay tres capas, y confundirlas es lo que hace que un sistema dé por
registrado lo que la DIAN rechazó:

**1. `success` del proveedor.** Solo dice que el proveedor *procesó la
petición*. No dice nada de la DIAN.

**2. `IsValid` de la DIAN.** Es quien manda. El sistema lo saca de la respuesta
SOAP que viene anidada dentro de la del proveedor. Llega como el texto
`"true"`/`"false"`, no como booleano — leerlo mal daría todo por aceptado.

**3. El nombre del ApplicationResponse.** La DIAN devuelve el nombre del
archivo XML que generó, y **empieza por `ar` + el código del evento**:
`ar033089020603400022FEVFEV568` es un 033. El sistema lo lee y lo compara con
lo que pidió. Es la única forma de comprobar que se registró el evento que se
quería y no otro.

De ahí salen los tres estados posibles:

| Estado | Significa |
|---|---|
| **Aceptado por la DIAN** | `IsValid = true`. El evento quedó registrado, con su CUDE. |
| **Rechazado por la DIAN** | Llegó, pero la DIAN lo rechazó. El mensaje trae la regla (`LGC62`, etc.). |
| **No llegó a la DIAN** | Falló la comunicación o el proveedor. Se puede reintentar. |

---

## 8. La alerta que no hay que ignorar

Si alguna vez ves esta notificación en rojo:

> ⚠️ **La DIAN registró un evento distinto.** Se pidió el 032 y la DIAN
> confirmó el 033. No registres más eventos sobre esta factura y avisa a
> soporte.

**Párate ahí.** Significa que la correspondencia entre los eventos del
proveedor y los códigos de la DIAN no es la que el sistema asume, y un evento
equivocado puede haber convertido la factura en título valor o haberla
rechazado para siempre.

**Por qué existe esa comprobación.** El manual del proveedor trae el mapeo
`event_id` → código DIAN **tres veces y no coinciden**. La tabla de códigos, el
diagrama de flujo y las reglas de negocio dicen lo mismo:

```
1 → 030   2 → 031   3 → 032   4 → 033   5 → 034
```

Pero la sección de *ejemplos* dice otra cosa: titula «Evento 031» un cuerpo con
`event_id: 2` llamándolo recibo del bien, y «Evento 034» uno con `event_id: 5`
llamándolo rechazo.

Se eligió el primero, porque coincide en tres sitios y es el único internamente
coherente: la regla «el 033 exige el 030 y el 032» solo tiene sentido con ese
mapeo. Pero como equivocarse aquí es caro, el sistema **verifica después de
enviar** qué quedó registrado de verdad y lo guarda en la columna
`dian_code_confirmado`. Si el mapeo estuviera mal, se sabe en el primer envío y
no meses después.

> **Antes de usarlo en producción:** registra un **030 en habilitación** sobre
> una factura de prueba a crédito y confirma que la DIAN devuelve un `ar030`.
> Es el único evento que no compromete nada, y con eso queda verificado el
> mapeo completo.

---

## 9. Errores frecuentes

| Lo que sale | Qué pasa realmente |
|---|---|
| «Xml con CUFE … no encontrado» | No es un rechazo de la DIAN: en el proveedor, los eventos de esa empresa apuntan a **habilitación**. Tienen su propio ambiente (`event_type_environment_id`), distinto del de facturación. Se corrige volviendo a aplicar «Producción» en la configuración DIAN de la empresa. |
| `LGC62` o «la factura no es a crédito» | Los eventos RADIAN solo aplican a facturas a crédito. En una de contado no hay nada que registrar. |
| «Este documento ya tiene registrado el evento 030» | Ya está hecho. Mira «Ya registrados ante la DIAN» en el formulario. |
| «La DIAN exige registrar antes: …» | Falta un eslabón de la cadena. Regístralo y vuelve. |
| «El documento no tiene CUFE» | El documento llegó incompleto de la DIAN. Vuelve a extraerlo. |
| «La empresa no tiene la facturación electrónica configurada» | Falta el token de la DIAN en la configuración de la empresa. |
| «Un rechazo exige el motivo» | Elige uno de los cuatro motivos. |

---

## 10. Qué queda guardado

Todo, en la tabla `dian_radian_events`, **incluidos los intentos que
fallaron**. Dos razones:

- El motivo del rechazo de la DIAN es lo único que explica por qué una factura
  no llegó a ser título valor, y hay que poder volver a leerlo.
- Un rechazo (031) es irreversible: **quién lo registró y cuándo no puede
  depender de la memoria de nadie.**

De cada intento queda: el evento pedido, el código DIAN, el motivo de rechazo
si lo hubo, el estado, el CUDE, el nombre del XML, el código que la DIAN
confirmó, el mensaje y la respuesta completa.

> **CUDE y CUFE no son lo mismo.** El **CUFE** identifica la *factura*; el
> **CUDE** identifica el *evento*. Confundirlos lleva a consultar el documento
> equivocado en el portal de la DIAN.

---

## 11. Lo que hoy NO hace

Para que nadie lo busque:

- **No registra la aceptación tácita (034).** No se envía: la pone la DIAN sola
  a los 3 días hábiles.
- **No hay columna de eventos en el listado.** Para saber qué eventos tiene una
  factura hay que abrir la acción **Evento RADIAN** y mirar «Ya registrados».
  Es la mejora más evidente pendiente.
- **No hay eventos de endoso ni de limitación de circulación** (036 en
  adelante). Eso es la parte de RADIAN que usa quien *vende* sus facturas, no
  quien las recibe.
- **No registra eventos sobre las facturas que nosotros emitimos.** El
  extractor sí puede traerlas («Enviados»), pero los eventos los registra el
  adquiriente, no el emisor.
- **La columna `radian_status`** del documento recibido existe en la base pero
  **hoy no la llena nadie**. Estaba prevista para guardar el estado RADIAN que
  reporta la propia DIAN en su listado.

---

## Apéndice técnico

| Pieza | Archivo |
|---|---|
| Catálogo de eventos, efectos, requisitos y motivos | `app/Services/Dian/RadianEvents.php` |
| Envío, validaciones y lectura de la respuesta | `app/Services/Dian/RadianEventSender.php` |
| Llamada al proveedor y lectura del sobre SOAP | `app/Services/Dian/DianApiClient.php` |
| Registro de cada intento | `app/Models/Dian/RadianEvent.php` |
| Pantalla | `app/Filament/App/Resources/Dian/ReceivedDocumentResource.php` |
| Tabla | `database/migrations/2026_12_12_110000_create_dian_radian_events_table.php` |
| Pruebas (10) | `tests/Feature/DianRadianTest.php` |

**Endpoint del proveedor:** `POST /api/ubl2.1/send-event-data`

```json
{
  "event_id": 1,
  "type_rejection_id": null,
  "sendmail": false,
  "document_reference": { "cufe": "<cufe de la factura>" }
}
```

`type_rejection_id` va **explícito aunque sea `null`**: el manual del proveedor
avisa de que omitirlo da error de validación.

**Dónde mirar cuando algo sale raro:** la respuesta cruda de cada intento queda
en `dian_radian_events.response`. Y si la DIAN registra un evento distinto del
pedido, queda un `Log::error` con «RADIAN: la DIAN registró un evento distinto
del solicitado».

---

Ver también: `docs/NOTAS_CREDITO_DIAN.md` y `docs/MANUAL_IMPLEMENTACION.md`.
