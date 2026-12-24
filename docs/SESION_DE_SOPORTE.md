# Entrar como un usuario del cliente (sesión de soporte)

Acción del SuperAdmin: **Compañías → (fila) → Editar → pestaña Usuarios →
(fila del usuario) → Entrar como**.

Deja ver el sistema exactamente como lo ve ese usuario —sus permisos, su
sede, su turno de caja, los módulos que tiene activos— y volver al SuperAdmin
con un botón.

---

## Para qué sirve

La mitad de los reportes de soporte no se reproducen desde afuera. «No me
aparece el botón de anular», «el POS no me deja cobrar», «no veo el reporte»:
casi siempre es un permiso, un rol, una sede sin resolución o una caja sin
abrir, y desde el SuperAdmin no se ve ninguna de esas cosas.

Lo que había antes era pedirle la clave al cliente —que nunca se debe pedir— o
cambiársela desde el panel, dejándolo por fuera justo mientras uno revisa lo
que no le funciona.

## Cómo se usa

1. Abre la empresa en **Compañías** y ve a la pestaña **Usuarios**.
2. En la fila del usuario, **Entrar como**. Si quieres, escribe el motivo: es
   opcional y queda en la bitácora de la empresa.
3. Quedas dentro del panel del cliente, con una **barra roja arriba** que dice
   como quién estás.
4. Para salir, **← Volver al SuperAdmin** en esa misma barra.

La sesión vive en el navegador: si cierras la pestaña o se vence la sesión,
se acaba sola. No queda nada que alguien tenga que apagar después.

## Qué NO deja hacer

- **Entrar como otro superadministrador.** No ayuda a ningún cliente y
  convertiría un panel de soporte en otro.
- **Entrar como un usuario que de todos modos no podría entrar** —inactivo,
  empresa inactiva, suscripción vencida—. El botón sale deshabilitado y al
  pasar el mouse dice por qué. Son los mismos motivos que avisa el cambio de
  contraseña, porque viven en un solo sitio (`AccesoAlPanel`).
- **Anidar sesiones.** Primero se vuelve al SuperAdmin, después se entra como
  otro usuario.

## Qué queda registrado

Todo, y **en la bitácora de la empresa**, no en un registro interno que solo
vemos nosotros. El cliente tiene derecho a saber quién entró a su sistema.

| Línea | Cuándo |
|---|---|
| «Soporte entró como el usuario» | al entrar, con el motivo si se escribió |
| «Soporte salió de la sesión» | al volver, con cuánto duró |

Las dos quedan firmadas por el superadministrador, no por el cliente.

Y mientras la sesión está abierta, **cada movimiento que se audite lleva
pegado el nombre de quien lo hizo de verdad**: en la columna «Quién» aparece
`Cajero Pérez · soporte: Juan David (SuperAdmin)`. Sin eso, un producto creado
por soporte aparecería a nombre del empleado del cliente, y el administrador
se pondría a buscar a alguien que no hizo nada.

Tampoco se finge un ingreso: entrar como el cliente **no** deja un «inició
sesión» a su nombre. Esa línea diría que su cajero entró a las once de la
noche.

## Lo que hay que tener en cuenta

Dentro de la sesión **se puede hacer todo lo que puede hacer ese usuario**:
facturar, anular, borrar. No es un modo de solo lectura, a propósito —la mitad
de las veces hay que reproducir el problema para verlo—, pero eso significa
que la responsabilidad de no tocar nada es de quien entra.

Dos costumbres que valen la pena:

- Escribe el motivo. Al cliente que mire su bitácora le cambia «entró
  soporte» por «entró soporte por el caso del POS».
- Vuelve al SuperAdmin cuando termines, no cierres la pestaña. Es lo que deja
  la línea de salida con la duración.
