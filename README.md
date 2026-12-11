# Back-Carritos — API REST & WebSockets Engine

Núcleo backend del sistema de transporte universitario. Desarrollado con **Laravel 12**, **PHP 8.2+**, **PostgreSQL 15**, **Redis 7**, **Laravel Reverb** (servidor de WebSockets) e integración con el motor de rutas **OSRM**.

---

## 🏗️ Arquitectura por Capas

El backend implementa una arquitectura desacoplada y orientada al dominio con estricta separación de responsabilidades:

```mermaid
flowchart TD
    Cliente["Petición HTTP / Cliente WS"] --> Routing["routes/api.php & routes/channels.php"]
    Routing --> Middleware["Middleware\n(JWT, Permisos propios, Geocerca)"]
    Middleware --> Controllers["app/Http/Controllers\n(Recepción, Validación FormRequest, Respuestas)"]
    
    Controllers --> Services["app/Services\n(Reglas de Negocio, Transacciones, Orquestación)"]
    Services --> Helpers["app/Helpers\n(GeoHelper / Cálculos Espaciales OSRM)"]
    Services --> Repositories["app/Repositories\n(Abstracción de Datos & Queries Optimizadas)"]
    Repositories --> Models["app/Models (Eloquent ORM)"]
    Models --> PostgreSQL[("PostgreSQL 15\nTransacciones & Datos")]
    
    Models -.-> Observers["app/Observers\n(TripObserver, UserObserver, etc.)"]
    Observers --> BroadcastService["ReportService / Reverb Events"]
    BroadcastService --> Reverb["Laravel Reverb\nWebSockets Broadcast"]
    
    Services --> Jobs["app/Jobs\n(SendPushNotificationJob)"]
    Jobs --> RedisQueue[("Redis 7 / Database Queue")]
    RedisQueue --> ExpoPush["Expo Push Service API"]
```

### 1. Controladores (`app/Http/Controllers`)
Capa encargada de recibir las peticiones HTTP, validar la entrada mediante Form Requests y devolver respuestas JSON consistentes. No contiene lógica de negocio pesada:
- `AuthController`: autenticación mediante JWT (login, refresh, logout, me, registro público de pasajeros).
- `TripController`: ciclo de vida completo del viaje (solicitar, cotizar desvío para carpooling, aceptar, iniciar trayecto, cancelar, drop-off y finalizar).
- `DriverLocationController`: ingesta de coordenadas geográficas en tiempo real emitidas por los conductores.
- `AssignmentController`: asignación de conductores a vehículos y turnos operativos.
- `DestinationController`: gestión de paradas y destinos autorizados en el campus.
- `ReportController`: extracción de analíticas y reportes consolidados para la administración.
- `ComplaintController`: recepción y resolución de quejas entre usuarios del servicio.
- `TripRatingController`: gestión de calificaciones bidireccionales post-viaje.
- `AuditLogController`: trazabilidad y auditoría de acciones administrativas sensibles.

### 2. Servicios (`app/Services`)
Concentra la lógica de negocio, las reglas del dominio y la coordinación transaccional (`DB::transaction`):
- `TripService`: administra la máquina de estados de los viajes, valida la capacidad de asientos en los carritos y orquesta el agrupamiento de pasajeros en viajes compartidos.
- `LocationService`: procesa coordenadas, calcula proximidades, valida la geocerca perimetral y publica la telemetría vehicular.
- `TripRatingService`: calcula promedios de calificación y propaga calificaciones compartidas para viajes en grupo.
- `ReportService`: calcula métricas agregadas (viajes completados, cancelados, tiempos promedio) y dispara eventos de actualización en tiempo real para el dashboard.
- `ExpoPushService`: construye y despacha las notificaciones push hacia la infraestructura de Expo.
- `DisconnectService`: gestiona el flujo de solicitud y aprobación de desconexión de turno para conductores.

### 3. Repositorios (`app/Repositories`)
Aíslan las consultas a la base de datos de la lógica de negocio, promoviendo la reutilización y facilitando las pruebas unitarias:
- `TripRepository`: consultas complejas con eager loading (`passenger`, `driver`, `destination`, `positions`), filtrado por fechas y estados.
- `UserRepository`: operaciones sobre usuarios, asignación de roles y estados operativos.
- `AssignmentRepository`: consultas de turnos activos y relación vehículo-conductor.
- `ReportRepository`: consultas agregadas, conteos por franja horaria y métricas de rendimiento.
- `ComplaintRepository`, `DestinationRepository`, `VehicleRepository`: persistencia especializada.

### 4. Observadores (`app/Observers`)
Garantizan la reactividad del sistema ante mutaciones en las entidades críticas:
- `TripObserver`: intercepta eventos `created`, `updated` y `deleted` sobre el modelo `Trip` y ejecuta automáticamente `broadcastDashboardUpdates()`.
- `UserObserver`: detecta cambios de estado o altas de usuarios y actualiza las métricas en vivo.
- `ComplaintObserver`: emite alertas automáticas al panel cuando se radica un nuevo reclamo.
- `DestinationObserver`: propaga cambios en puntos de parada hacia el mapa en tiempo real.

### 5. Asistentes / Helpers (`app/Helpers`)
- `GeoHelper`: implementa el algoritmo de validación geoespacial para Carpooling mediante consultas a la API de **OSRM** (`isDetourValid`). Compara la distancia y duración de la ruta directa frente a la ruta con desvío.
  > **Criterio de Aceptación de Desvío en Campus:**
  > - Incremento máximo de distancia: `<= 600 metros`.
  > - Incremento máximo de duración: `<= 240 segundos (4 minutos)`.
  > Si cualquiera de los umbrales se supera, la solicitud de carpooling se rechaza para no perjudicar al pasajero a bordo.

---

## 🔴 Configuración de Redis y Casos de Uso

Redis 7 se utiliza como caché en memoria y broker de mensajería:

```mermaid
flowchart LR
    Redis[("Redis 7.0")]
    Redis -->|DB 0| SessionStore["Gestión de Sesiones\nSESSION_DRIVER=redis"]
    Redis -->|DB 0| QueueBroker["Broker de Colas\nQUEUE_CONNECTION=redis"]
    Redis -->|DB 1| CacheStore["Cache de Aplicación\nCACHE_STORE=redis"]
    Redis -->|Pub/Sub| ReverbScale["Escalado Horizontal Reverb\nREVERB_SCALING_ENABLED=true"]
```

### 1. Cache de Aplicación (`CACHE_STORE=redis`)
- Almacena en memoria consultas de alta frecuencia y baja mutación (destinos activos, configuraciones de geocerca, permisos de rol).
- Utiliza la base de datos Redis dedicada (`REDIS_CACHE_DB=1` por defecto) para evitar colisiones con colas o sesiones.

### 2. Colas Asíncronas (`QUEUE_CONNECTION=redis`)
- Desacopla tareas pesadas del ciclo de vida HTTP. El envío de notificaciones push móviles mediante `SendPushNotificationJob` se coloca en la cola Redis `default` y es procesado en segundo plano por el worker.
- Monitoreo y reintentos automáticos configurados con backoff exponencial.

### 3. Manejo de Sesiones (`SESSION_DRIVER=redis`)
- Almacena tokens de sesión y estados temporales con expiración automática (`SESSION_LIFETIME=120`), permitiendo balanceo de carga sin pérdida de estado.

### 4. Escalado Horizontal de WebSockets (Reverb Scaling)
- Cuando el número de conexiones simultáneas crece, Reverb permite múltiples nodos sincronizados mediante Redis Pub/Sub:
  ```env
  REVERB_SCALING_ENABLED=true
  REVERB_SCALING_CHANNEL=reverb
  REDIS_HOST=127.0.0.1
  REDIS_PORT=6379
  ```

---

## ⚡ Laravel Reverb (WebSockets en Tiempo Real)

Laravel Reverb proporciona comunicación bidireccional instantánea sin necesidad de depender de servicios de terceros como Pusher comercial.

### Canales y Eventos del Sistema

| Canal | Tipo | Evento Transmitido | Propósito |
| :--- | :--- | :--- | :--- |
| `admin-dashboard` | Público / Presencia | `DashboardStatsUpdated` | Métricas operativas en vivo (viajes, activos, quejas). |
| `private-trip.{tripId}` | Privado | `TripLocationUpdated` | Coordenadas en tiempo real del vehículo durante el viaje. |
| `private-trip.{tripId}` | Privado | `PassengerBoarded` | Notifica al pasajero que fue abordado exitosamente. |
| `private-trip.{tripId}` | Privado | `PassengerDroppedOff` | Confirma la bajada del pasajero en destino. |
| `private-trip.{tripId}` | Privado | `TripFinished` | Fin de la carrera, solicita calificación. |
| `private-drivers.location` | Privado | `DriverGlobalLocationUpdated` | Posición en vivo de todos los choferes para el mapa administrativo. |
| `private-driver.{driverId}` | Privado | `NewTripRequest` | Nueva solicitud de carrera asignada al conductor. |
| `private-driver.{driverId}` | Privado | `DriverDisconnectApproved` | Notificación de aprobación para finalizar turno. |

---

## 🗺️ Integración con PostgreSQL y OSRM

- **PostgreSQL 15:** Persistencia relacional ACID. Diseñado para manejar índices espaciales y transacciones de alta concurrencia en la asignación de viajes.
- **OSRM (Open Source Routing Machine):** Servicio de enrutamiento basado en grafos viales de OpenStreetMap. Calcula rutas óptimas (`/route/v1/driving/`) y proporciona matrices de distancia y duración en milisegundos para las decisiones de carpooling de `GeoHelper`.

---

## 📋 Variables de Entorno Clave (`.env`)

| Variable | Valor Típico | Descripción |
| :--- | :--- | :--- |
| **`APP_ENV`** | `local` / `production` | Entorno de ejecución de la aplicación. |
| **`APP_DEBUG`** | `true` / `false` | Depuración en respuestas de error (siempre `false` en prod). |
| **`CORS_ALLOWED_ORIGINS`** | `http://localhost:5175,http://localhost:8081` | Orígenes web y móviles permitidos para peticiones CORS. |
| **`DB_CONNECTION`** | `pgsql` | Driver de base de datos relacional. |
| **`DB_HOST`** / **`DB_PORT`** | `127.0.0.1` / `5432` | Host y puerto de PostgreSQL. |
| **`DB_DATABASE`** | `carritos` | Nombre de la base de datos. |
| **`CACHE_STORE`** | `redis` (o `database`) | Almacén de cache (el proyecto asume `redis`). |
| **`QUEUE_CONNECTION`** | `redis` (o `database`) | Manejador de colas para jobs asíncronos. |
| **`SESSION_DRIVER`** | `redis` (o `database`) | Driver para almacenamiento de sesiones. |
| **`REDIS_CLIENT`** | `phpredis` | Extensión de PHP para conectar con Redis. |
| **`REDIS_HOST`** / **`PORT`** | `127.0.0.1` / `6379` | Host y puerto del servidor Redis. |
| **`REDIS_CACHE_DB`** | `1` | Índice de base de datos Redis para cache. |
| **`JWT_SECRET`** | Cadena hash | Llave criptográfica para firma de tokens JWT. |
| **`JWT_TTL`** | `60` | Tiempo de vida del token JWT en minutos. |
| **`REVERB_APP_ID`** | `app-id` | Identificador único de aplicación Reverb. |
| **`REVERB_APP_KEY`** | `app-key` | Clave pública de conexión para clientes Echo. |
| **`REVERB_APP_SECRET`** | `app-secret` | Secreto del servidor Reverb para autorizaciones. |
| **`REVERB_HOST`** / **`PORT`** | `localhost` / `8080` | Host y puerto donde escucha el servidor de WebSockets. |
| **`REVERB_SCHEME`** | `http` / `https` | Protocolo de transporte de WebSockets. |
| **`OSRM_URL`** | `http://127.0.0.1:5000/route/v1/driving/` | Endpoint base del servicio OSRM para cálculo de rutas. |
| **`CAMPUS_GEOFENCE_ENABLED`**| `true` / `false` | Activa o suspende la validación de geocerca del campus. |
| **`CAMPUS_CENTER_LAT`** | `-0.9525` | Latitud del centro geográfico del campus. |
| **`CAMPUS_CENTER_LNG`** | `-80.7450` | Longitud del centro geográfico del campus. |
| **`CAMPUS_RADIUS_KM`** | `1.5` | Radio permitido en kilómetros alrededor del centro. |

---

## 🐳 Ejecución con Docker Compose

El proyecto incluye un entorno Docker preconfigurado que levanta el stack completo:

```yaml
# Servicios provistos en docker-compose.yml:
# - app: Servidor Laravel (PHP 8.2 FPM / CLI) en puerto 8000
# - db: PostgreSQL 15 Alpine en puerto 5432
# - redis: Redis 7 Alpine en puerto 6379
# - reverb: Laravel Reverb Server en puerto 8080
# - osrm: motor de rutas en puerto 5000 (osrm-prepare genera el grafo la primera vez)
```

Para iniciar todos los servicios:
```bash
docker compose up -d
```

Para aplicar migraciones dentro del contenedor:
```bash
docker compose exec app php artisan migrate --seed
```

---

### OSRM

El mapa de Manta está en `osrm/manta.osm.pbf`. El primer arranque genera el grafo en el volumen `osrmdata`; los siguientes lo reutilizan. Para levantar solo el motor de rutas: `docker compose up -d osrm`. Si cambia el mapa, hay que regenerar: `docker compose down` y `docker volume rm <proyecto>_osrmdata`.

Datos del mapa © colaboradores de [OpenStreetMap](https://www.openstreetmap.org/copyright), bajo licencia ODbL.

---

## 💻 Instalación y Ejecución Local (Nativa)

### 1. Instalación de dependencias:
```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan jwt:secret
```

### 2. Migraciones y Seeders:
```bash
php artisan migrate
php artisan db:seed
```

### 3. Servicios en ejecución concurrente:
```bash
# Terminal 1: API REST
php artisan serve --host=0.0.0.0 --port=8000

# Terminal 2: Servidor Reverb WebSockets
php artisan reverb:start --host=0.0.0.0 --port=8080

# Terminal 3: Procesador de Colas
php artisan queue:work --queue=default --tries=3

# Terminal 4: Programador de tareas (OBLIGATORIO: sin él las solicitudes nunca expiran)
php artisan schedule:work
```

Con Docker, los servicios `queue`, `scheduler` y `reverb` de `docker-compose.yml` ya hacen lo anterior.

> **Requisito:** `php artisan schedule:work` (o el servicio `scheduler` de Docker) es **obligatorio** para que las solicitudes de viaje expiren: es quien ejecuta `trips:cancel-expired` cada minuto.

### Acceso, sesiones revocadas y solicitudes expiradas

- **Una sola regla de acceso** (`DriverAccessService`): la usan el login y el middleware `driver_access` de las rutas `role:conductor`. El login además exige estar dentro del horario (o tener un evento activo); por petición solo se validan las banderas (usuario, asignación, horario activo, vehículo no inactivo) para no expulsar a un conductor en pleno viaje.
- **Códigos de error 403** `{ error, message, code }`: `ACCOUNT_INACTIVE` (cuenta desactivada) y `ASSIGNMENT_INACTIVE` (sin asignación activa, horario o vehículo inactivo). Los clientes los tratan como un 401: limpian la sesión y vuelven al login.
- **`SessionRevoked`** (broadcast `.SessionRevoked`, canal privado `user.{id}`, payload `{ code, message }`): se emite al desactivar o eliminar un usuario (cualquier rol), desactivar o eliminar una asignación, desactivar un horario, inactivar un vehículo, o desactivar/eliminar/recortar un evento del que dependía el conductor. Los conductores con viaje ACCEPTED/STARTED se omiten en los efectos masivos. Desactivar un usuario o asignación con viaje en curso responde 409 «No se puede desactivar: tiene un viaje en curso.».
- **`NewTripRequest`** ya no va al canal compartido `drivers`: se envía a `driver.{id}` de cada conductor elegible (activo, en línea, libre, vehículo disponible y fuera de un evento activo). Aceptar un viaje con el vehículo en un evento activo responde 409.
- **Estado `EXPIRADO` (id 6, `State::EXPIRED`)**: tras `State::MAX_REQUEST_ATTEMPTS` (3) solicitudes sin conductor, el comando `trips:cancel-expired` deja el viaje en `EXPIRADO`, emite `TripExpired` (canal `passenger.{id}`, payload `{ trip_id, message }`) y envía el push «Solicitud expirada». Antes del límite reintenta (cancela y recrea). Tras actualizar el código ejecuta `php artisan db:seed --class=StateSeeder` (o `migrate:fresh --seed`) para crear el estado.
La imagen no carga datos de demostración: ejecuta `php artisan db:seed` solo en desarrollo.

---

## 🧪 Pruebas Automatizadas

El proyecto cuenta con suites de pruebas funcionales y de integración con PHPUnit:

```bash
# Ejecutar todas las pruebas del backend
php artisan test

# Ejecutar pruebas críticas de seguridad y ciclo de viaje
php artisan test --filter="AuthApiTest|TripLifecycleTest|TripRatingServiceTest"
```

Las pruebas de feature usan PostgreSQL (los reportes usan `ilike`, `::numeric` y `EXTRACT`) y `RefreshDatabase`.
Antes de correrlas, crea una base **vacía** para pruebas (por defecto `carritos_test`):

```bash
createdb -h 127.0.0.1 -U postgres carritos_test   # o: CREATE DATABASE carritos_test;
```

- El nombre se cambia con `DB_DATABASE_TESTING` en tu `.env` (o por comando: `DB_DATABASE_TESTING=mi_test php artisan test`).
- Host, puerto y credenciales salen de las variables `DB_*` de tu `.env`; la base de desarrollo no se toca.
- `RefreshDatabase` borra todas las tablas de esa base en cada corrida. Por eso las pruebas se niegan a correr
  si el nombre no contiene `test`.
- Redis, Reverb y OSRM no hacen falta: las pruebas usan caché en memoria, cola síncrona y broadcast desactivado.
- Para correr solo las pruebas sin base de datos (con mocks): `php artisan test --testsuite=Unit`.
