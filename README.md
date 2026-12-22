# Barbería

Aplicación web en Laravel 12 para gestionar las citas de una barbería con un solo barbero.

## Funciones

- Portada con servicios, horario semanal, dirección y formulario de solicitud de cita.
- Wizard de reserva en 3 pasos: servicio → fecha y hora → datos del cliente.
- Disponibilidad por fecha (`/disponibilidad?fecha=YYYY-MM-DD`): turnos libres, horario del día, vacaciones y horas ya ocupadas.
- Cancelación y reprogramación por enlace personal con token único. La cancelación real se hace por POST con CSRF.
- Panel del barbero: citas del día y próximas, completar o cancelar citas.
- Administración del horario semanal, días bloqueados (vacaciones), precios y duración de servicios, y dirección del negocio.
- Correo de confirmación con enlaces para cancelar y reprogramar.
- Anti-doble-reserva: transacción con `lockForUpdate` y restricción única `(fecha_cita, hora_cita, slot_activo)`.

## Requisitos

- PHP 8.2 o superior con las extensiones habituales de Laravel (`pdo_sqlite` o `pdo_mysql`, `mbstring`, `xml`, `curl`, `zip`).
- Composer.
- Node.js y npm.
- SQLite (por defecto) o MySQL/MariaDB.

## Instalación

```bash
git clone https://github.com/Alejandro2637/Barberia.git
cd Barberia

composer install
cp .env.example .env
php artisan key:generate

# Opción A: SQLite (lo que trae .env.example)
touch database/database.sqlite
php artisan migrate --seed

# Opción B: MySQL
# Edita .env: DB_CONNECTION=mysql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD
# Luego: php artisan migrate --seed

npm install
npm run build   # o `npm run dev` durante el desarrollo
php artisan serve
```

La aplicación queda en `http://localhost:8000`.

## Configuración

- `.env`: copia de `.env.example`. No subas `.env` al repositorio.
- Correo: en producción configura un SMTP real (`MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`). Con `MAIL_MAILER=log`, los enlaces con token van a `storage/logs/laravel.log` y no llegan al cliente.
- `APP_DEBUG=false` en producción. Los fallos al enviar el correo de confirmación no rompen la cita y quedan registrados en el log.
- Rol de barbero: el registro crea usuarios con rol cliente. El rol `barber` se asigna manualmente en la columna `role` de la tabla `users`. Las rutas de `/dashboard` y `/admin` exigen `auth`, `verified` y el middleware `barber`.

## Rutas principales

| Método | Ruta | Descripción |
| --- | --- | --- |
| GET | `/` | Portada con servicios, horarios y formulario de cita |
| POST | `/index/store` | Crea una cita desde la portada |
| GET | `/reservar` | Wizard de reserva |
| POST | `/reservar` | Crea una cita desde el wizard |
| GET | `/disponibilidad?fecha=YYYY-MM-DD` | Turnos disponibles para una fecha |
| GET | `/cancelar-cita/{token}` | Muestra la confirmación de cancelación |
| POST | `/cancelar-cita/{token}` | Cancela la cita |
| GET | `/reprogramar-cita/{token}` | Formulario de reprogramación |
| POST | `/reprogramar-cita/{token}` | Aplica la nueva fecha y hora |
| GET | `/dashboard` | Panel del día (solo barbero) |
| GET/POST | `/admin/horarios`, `/admin/servicios`, `/admin/datos`, `/admin/vacaciones` | Administración (solo barbero) |
| POST | `/citas/{cita}/completar`, `/citas/{cita}/cancelar` | Acciones del barbero sobre una cita |

## Pruebas

```bash
php artisan test
```

## Estructura útil

- `app/Http/Controllers/ReservaController.php`: disponibilidad, reserva desde el wizard, cancelación y reprogramación por enlace.
- `app/Http/Controllers/SolicitudController.php`: reserva desde la portada y acciones del barbero sobre citas.
- `app/Models/Citas.php`: modelo de cita; crea la cita con control de hueco (`reservar`) y envía la confirmación (`enviarConfirmacion`).
- `app/Http/Requests/CitaRequest.php`: validación del formulario de la portada.
- `routes/web.php`: rutas públicas y grupos `auth`, `verified` y `barber`.

## Licencia

MIT.
