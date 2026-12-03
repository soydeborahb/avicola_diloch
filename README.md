# Avícola Diloch — Web + Tarjeta de Fidelización (HTML, CSS, JS + PHP/MySQL)

Proyecto optimizado para **Hostinger Unlimited**, sin Node.js ni pasos de compilación (`build`):
- **Frontend**: **HTML5 + CSS3 + JavaScript puro** ([index.html](public_html/index.html), [styles.css](public_html/css/styles.css), [app.js](public_html/js/app.js)), manteniendo exactamente el diseño y flujo de Avícola Diloch.
- **Backend ligero**: **PHP 8 + PDO + MySQL/MariaDB** en `public_html/api/` para que los puntos del cliente y la caja del local funcionen compartidos en tiempo real y con seguridad bancaria.

---

## 1. Estructura de carpetas

```text
.
├── .agents/skills/                 # Skills de Antigravity IDE (billetera, auth/RBAC, deploy)
├── .github/workflows/
│   ├── ci.yml                      # Validación automática en GitHub (sintaxis PHP y cero secretos)
│   └── deploy.yml                  # Despliegue automático FTPS de public_html/ a Hostinger
├── database/
│   ├── schema.sql                  # Esquema inicial MySQL/MariaDB + sucursales y premios
│   ├── seed.php                    # Script CLI opcional para crear usuarios demo en local
│   └── reconcile-check.sql         # Auditoría SQL de libro mayor
└── public_html/                    # <-- Carpeta lista para subir a `public_html` de Hostinger
    ├── .htaccess                   # Bloquea acceso directo a config.php, activa Gzip y caché
    ├── index.html                  # Vistas públicas, auth, panel cliente y panel admin/caja
    ├── css/styles.css              # Estilos puros + modo oscuro + tarjeta de sellos
    ├── js/app.js                   # Lógica cliente/admin en JavaScript puro
    ├── images/logo-diloch.jpg      # Logo optimizado en caché (12.7 KB)
    └── api/
        ├── config.example.php      # Plantilla de conexión MySQL (copiar a config.php)
        ├── _bootstrap.php          # PDO, sesiones HttpOnly, RBAC y bitácora audit_logs
        ├── health.php              # Prueba rápida de PHP + MySQL
        ├── public.php              # Sucursales, productos y opciones de premio
        ├── auth.php                # Registro, login, logout, recuperar
        ├── wallet.php              # Tarjeta, compras, premios, perfil, contraseña
        ├── admin.php               # KPIs/gráficos, caja, clientes, premios, roles, IPs, auditoría forense
        └── accounting.php          # Contabilidad: ingresos, egresos, libro diario, balance general y cuadro de caja
```

---

## 2. Cómo subirlo a Hostinger Unlimited (sin Node.js)

1. **Crear la base de datos MySQL en Hostinger hPanel**:
   - Entra a **hPanel -> Bases de datos -> Bases de datos MySQL** y crea tu BD + usuario + contraseña.
   - Abre **phpMyAdmin -> Importar** y sube `database/schema.sql`.
2. **Subir los archivos a `public_html`**:
   - **Opción A (Administrador de Archivos / ZIP)**: comprime el *contenido* de `public_html/` y súbelo dentro de la carpeta `public_html` de Hostinger (o conecta GitHub en **hPanel -> Avanzado -> Git** apuntando a tu repositorio).
3. **Configurar la conexión MySQL**:
   - Dentro de `public_html/api/`, duplica o renombra `config.example.php` a `config.php` y coloca tus credenciales reales de Hostinger (`db_name`, `db_user`, `db_pass`, `app_url`).
   - `.htaccess` protege automáticamente `config.php` para que nadie pueda verlo desde el navegador.
4. **Crear tu primer usuario Administrador**:
   - Entra a tu dominio (`https://tudominio.com/#registro`) y regístrate con tu correo de administrador.
   - En **phpMyAdmin -> SQL**, ejecuta una sola vez:
     ```sql
     UPDATE users SET role = 'ADMIN' WHERE email = 'tu-correo@diloch.com';
     ```
   - Vuelve a iniciar sesión y entrarás al panel **Diloch Admin** (`#admin`).
   - Para verificar que todo conecta bien, abre `https://tudominio.com/api/health.php` (debe responder `{"status":"ok","database":"connected"}`).

---

## 3. Cómo trabajar en local (HTML, CSS, JS + PHP/MySQL)

- **Para editar y ver diseño HTML/CSS/JS**: abre `public_html/index.html`, `public_html/css/styles.css` y `public_html/js/app.js` en tu editor (puedes usar Live Server para previsualizar el diseño estático).
- **Para probar todo conectado a MySQL en Windows**:
  1. Instala **Laragon** o **XAMPP** (trae PHP 8 + MySQL + phpMyAdmin en un solo clic).
  2. Crea la base `avicola_diloch_wallet` en phpMyAdmin e importa `database/schema.sql`.
  3. Copia `public_html/api/config.example.php` a `public_html/api/config.php` con tus datos locales (`db_host => '127.0.0.1'`, `db_user => 'root'`, `db_pass => ''`).
  4. *(Opcional)* Si quieres datos demo (`admin@diloch.com`, `caja@diloch.com`, `cliente@ejemplo.com`, `D001`..`D003` con clave `Diloch2026!`), corre una vez:
     ```bash
     php database/seed.php
     ```
  5. Apunta el servidor PHP a `public_html/`:
     ```bash
     php -S 127.0.0.1:8000 -t public_html
     ```
     y abre `http://127.0.0.1:8000`.

---

## 4. Flujo automático hacia Hostinger (`git push` → GitHub → Hostinger)

- Nunca subas `public_html/api/config.php` ni `.env` (ya están protegidos en `.gitignore` y bloqueados en `.github/workflows/`).
- El workflow [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml) publica automáticamente **solo el contenido de `public_html/`** en Hostinger vía FTPS cada vez que haces `git push` a `main`, excluyendo `api/config.php` para no sobrescribir tus credenciales de producción.
- Configura estos Secrets en tu repositorio de GitHub (**Settings → Secrets and variables → Actions**):
  - `FTP_SERVER`: Host o IP FTP de Hostinger (p. ej. `ftp.tudominio.com` o la IP que muestra hPanel).
  - `FTP_USERNAME`: Usuario FTP creado en **Hostinger hPanel → Archivos → Cuentas FTP** (apuntando al directorio `public_html`).
  - `FTP_PASSWORD`: Contraseña de esa cuenta FTP.
  - `FTP_SERVER_DIR` *(opcional)*: Déjalo sin crear si la cuenta FTP ya apunta a `public_html`; si apunta a la raíz de la cuenta, pon `/public_html/`.
  - `FTP_PROTOCOL` *(opcional)*: Por defecto usa `ftps` (puedes cambiarlo a `ftp` o `ftps-legacy` si fuera necesario).
- Si alguna actualización agrega cambios SQL en `database/`, haz backup en hPanel antes de importarlos en phpMyAdmin.
