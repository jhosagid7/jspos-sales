# PowerShell Post-Installation & Configuration Script for JSPOS Sales
param (
    [string]$ProjectDir = "",
    [string]$BackupTime = "20:00",
    [string]$VpsSyncUrl = "",
    [string]$VpsSyncToken = ""
)

if ($BackupTime -notmatch '^([01]\d|2[0-3]):[0-5]\d$') {
    $BackupTime = "20:00"
}

if (-not $ProjectDir) {
    $ProjectDir = (Resolve-Path ($PSScriptRoot + "\..")).Path
} else {
    $ProjectDir = (Resolve-Path $ProjectDir).Path
}

Set-Location $ProjectDir

$folderName = Split-Path $ProjectDir -Leaf
$cleanFolder = $folderName -replace '^jspos[-_]?', ''
$cleanDb = 'jspos_' + ($cleanFolder -replace '[^a-zA-Z0-9_]', '_')
$appUrl = 'http://' + $folderName + '.test'

# Detectar directorio de Laragon e inyectar ejecutables embebidos (PHP, MySQL, Composer, Apache) en PATH
$laragonDir = "C:\laragon"
if (-not (Test-Path $laragonDir)) {
    $drive = $ProjectDir.Substring(0,2)
    $laragonDir = "$drive\laragon"
}

if (Test-Path "$laragonDir\bin") {
    $laragonBinPaths = @(
        (Get-ChildItem -Path "$laragonDir\bin\php" -Directory -ErrorAction SilentlyContinue | Select-Object -ExpandProperty FullName),
        (Get-ChildItem -Path "$laragonDir\bin\mysql\*\bin" -Directory -ErrorAction SilentlyContinue | Select-Object -ExpandProperty FullName),
        (Get-ChildItem -Path "$laragonDir\bin\apache\*\bin" -Directory -ErrorAction SilentlyContinue | Select-Object -ExpandProperty FullName),
        "$laragonDir\bin\composer"
    ) | Where-Object { Test-Path $_ }
    if ($laragonBinPaths) {
        $env:PATH = ($laragonBinPaths -join ';') + ';' + $env:PATH
    }
}

# Habilitar extensiones esenciales en php.ini (zip, gd, fileinfo, pdo_mysql, mbstring, etc.)
if (Test-Path "$laragonDir\bin\php") {
    $phpIniFiles = Get-ChildItem -Path "$laragonDir\bin\php" -Filter "php.ini" -Recurse -ErrorAction SilentlyContinue
    foreach ($iniFile in $phpIniFiles) {
        try {
            $iniText = Get-Content $iniFile.FullName -Raw
            $extensions = @('zip', 'gd', 'fileinfo', 'pdo_mysql', 'mbstring', 'openssl', 'curl', 'pdo_sqlite', 'sqlite3', 'exif', 'intl')
            foreach ($ext in $extensions) {
                # 1. Descomentar si existe con punto y coma (;extension=zip o ; extension = zip)
                $iniText = $iniText -replace "(?m)^\s*;\s*extension\s*=\s*$ext\b.*$", "extension=$ext"
                $iniText = $iniText -replace "(?m)^\s*;\s*extension\s*=\s*php_$ext\.dll\b.*$", "extension=php_$ext.dll"
                
                # 2. Si no existe la linea activa "extension=zip" ni "extension=php_zip.dll", agregarla
                if ($iniText -notmatch "(?m)^\s*extension\s*=\s*(php_)?$ext(\.dll)?\b") {
                    $iniText += "`nextension=$ext`n"
                }
            }
            Set-Content -Path $iniFile.FullName -Value $iniText -NoNewline
        } catch {}
    }
}

Write-Host "Configurando proyecto: $folderName"
Write-Host "App URL: $appUrl"
Write-Host "Base de datos: $cleanDb"

# 1. Copiar .env si no existe
$envFile = "$ProjectDir\.env"
$envExample = "$ProjectDir\.env.example"
if (-not (Test-Path $envFile) -and (Test-Path $envExample)) {
    Copy-Item $envExample $envFile
}

# 2. Eliminar storage/installed y storage/app/client_id.txt si existen para que genere un ID unico de cliente por instalacion
$installedFile = "$ProjectDir\storage\installed"
if (Test-Path $installedFile) { Remove-Item $installedFile -Force }
$clientIdFile = "$ProjectDir\storage\app\client_id.txt"
if (Test-Path $clientIdFile) { Remove-Item $clientIdFile -Force }

# 3. Asegurar carpetas esenciales de Laravel y recrear enlace simbolico public\storage -> storage\app\public
foreach ($reqDir in @(
    "$ProjectDir\storage\framework\sessions",
    "$ProjectDir\storage\framework\views",
    "$ProjectDir\storage\framework\cache\data",
    "$ProjectDir\storage\logs",
    "$ProjectDir\bootstrap\cache"
)) {
    if (-not (Test-Path $reqDir)) { New-Item -ItemType Directory -Path $reqDir -Force | Out-Null }
}
$targetStorage = "$ProjectDir\storage\app\public"
$publicStorage = "$ProjectDir\public\storage"
if (-not (Test-Path $targetStorage)) { New-Item -ItemType Directory -Path $targetStorage -Force | Out-Null }
cmd /c "if exist `"$publicStorage`" ( rmdir /s /q `"$publicStorage`" )"
cmd /c "mklink /J `"$publicStorage`" `"$targetStorage`""

# 4. Modificar .env con la URL e identificadores del cliente, correo SMTP y servidor de licencias
if (Test-Path $envFile) {
    $content = Get-Content $envFile -Raw
    $content = $content -replace '(?m)^APP_DEBUG=.*', "APP_DEBUG=false"
    $content = $content -replace '(?m)^APP_URL=.*', "APP_URL=$appUrl"
    $content = $content -replace '(?m)^DB_DATABASE=.*', "DB_DATABASE=$cleanDb"
    if ($content -match '(?m)^DEBUGBAR_ENABLED=.*') {
        $content = $content -replace '(?m)^DEBUGBAR_ENABLED=.*', "DEBUGBAR_ENABLED=false"
    } else {
        $content += "`nDEBUGBAR_ENABLED=false`n"
    }

    # Inyección de Servidor Central de Licencias
    if ($content -match '(?m)^LICENSE_SERVER_IP=.*') {
        $content = $content -replace '(?m)^LICENSE_SERVER_IP=.*', "LICENSE_SERVER_IP=licencias.jhonnypirela.dev"
    } else {
        $content += "`nLICENSE_SERVER_IP=licencias.jhonnypirela.dev`n"
    }

    # Inyección automática de credenciales de correo SMTP para el cliente
    $mailSettings = [ordered]@{
        'MAIL_MAILER' => 'smtp'
        'MAIL_HOST' => 'smtp.gmail.com'
        'MAIL_PORT' => '587'
        'MAIL_USERNAME' => 'jhosagid77@gmail.com'
        'MAIL_PASSWORD' => '"sxoe btfc egja elwg"'
        'MAIL_ENCRYPTION' => 'tls'
        'MAIL_FROM_ADDRESS' => 'jhosagid77@gmail.com'
        'MAIL_FROM_NAME' => '"JSPOS Sales"'
    }
    foreach ($mKey in $mailSettings.Keys) {
        $mVal = $mailSettings[$mKey]
        if ($content -match "(?m)^$mKey=.*") {
            $content = $content -replace "(?m)^$mKey=.*", "$mKey=$mVal"
        } else {
            $content += "`n$mKey=$mVal`n"
        }
    }
    
    if (-not [string]::IsNullOrWhiteSpace($VpsSyncUrl) -and -not [string]::IsNullOrWhiteSpace($VpsSyncToken)) {
        $cleanVpsUrl = $VpsSyncUrl.Trim().TrimEnd('/')
        $cleanVpsToken = $VpsSyncToken.Trim()
        if ($content -match '(?m)^VPS_SYNC_URL=.*') {
            $content = $content -replace '(?m)^VPS_SYNC_URL=.*', "VPS_SYNC_URL=$cleanVpsUrl"
        } else {
            $content += "`nVPS_SYNC_URL=$cleanVpsUrl`n"
        }
        if ($content -match '(?m)^VPS_SYNC_TOKEN=.*') {
            $content = $content -replace '(?m)^VPS_SYNC_TOKEN=.*', "VPS_SYNC_TOKEN=$cleanVpsToken"
        } else {
            $content += "`nVPS_SYNC_TOKEN=$cleanVpsToken`n"
        }
    }

    if ($content -match '(?m)^APP_KEY=\s*$' -or $content -notmatch '(?m)^APP_KEY=') {
        $bytes = New-Object byte[] 32
        (New-Object Security.Cryptography.RNGCryptoServiceProvider).GetBytes($bytes)
        $genKey = 'base64:' + [Convert]::ToBase64String($bytes)
        $content = $content -replace '(?m)^APP_KEY=.*', "APP_KEY=$genKey"
    }
    Set-Content -Path $envFile -Value $content -NoNewline
}

# 5. Registrar dominio .test en archivo hosts de Windows
$hostsFile = "C:\Windows\System32\drivers\etc\hosts"
if (Test-Path $hostsFile) {
    try {
        $hostsContent = Get-Content $hostsFile -Raw
        if ($hostsContent -notmatch [regex]::Escape("$folderName.test")) {
            Add-Content -Path $hostsFile -Value "`n127.0.0.1      $folderName.test #laragon magic!" -ErrorAction SilentlyContinue
        }
    } catch {}
}

# 6. Detección de IPs y Generación de VirtualHost completo en Laragon (SITE, SITE3, SITE4, SITE5)
$site3 = (Get-NetIPAddress -AddressFamily IPv4 -InterfaceAlias 'Wi-Fi*','Ethernet*','Conexión*' -ErrorAction SilentlyContinue | Where-Object { $_.IPAddress -notlike '169.254*' -and $_.IPAddress -notlike '127.*' } | Select-Object -ExpandProperty IPAddress -First 1)
if (-not $site3) { $site3 = '127.0.0.1' }

# Prioridad a JSVPN Enterprise (Adaptador Wintun / Subred 100.x)
$site4 = (Get-NetIPAddress -AddressFamily IPv4 -InterfaceAlias '*JSVPN*','*Tailscale*','*ZeroTier*' -ErrorAction SilentlyContinue | Where-Object { $_.IPAddress -like '100.*' -or $_.IPAddress -notlike '169.254*' } | Select-Object -ExpandProperty IPAddress -First 1)
if (-not $site4) {
    $site4 = (Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue | Where-Object { $_.IPAddress -like '100.*' } | Select-Object -ExpandProperty IPAddress -First 1)
}
if (-not $site4) { $site4 = '127.0.0.1' }

$site5 = (Get-NetIPAddress -AddressFamily IPv4 -InterfaceAlias '*Tailscale*','*ZeroTier*' -ErrorAction SilentlyContinue | Where-Object { $_.IPAddress -ne $site4 -and $_.IPAddress -notlike '169.254*' -and $_.IPAddress -notlike '127.*' } | Select-Object -ExpandProperty IPAddress -First 1)
if (-not $site5) { $site5 = '127.0.0.1' }

$sitesDir = "$laragonDir\etc\apache2\sites-enabled"

if (Test-Path $sitesDir) {
    # Calcular puerto unico si hay múltiples sistemas instalados en el mismo servidor (ej. 80, 8081, 8082...)
    $existingConfs = Get-ChildItem -Path $sitesDir -Filter "auto.*.conf" -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne "auto.$folderName.test.conf" }
    $usedPorts = @(80)
    Get-ChildItem -Path $sitesDir -Filter "auto.*.conf" -ErrorAction SilentlyContinue | ForEach-Object {
        $content = Get-Content $_.FullName -Raw
        if ($content -match '(?i)Listen\s+(\d+)') {
            $usedPorts += [int]$matches[1]
        }
    }

    $assignedPort = 80
    if ($existingConfs -and $existingConfs.Count -gt 0) {
        $candidatePort = 8081
        while ($usedPorts -contains $candidatePort) {
            $candidatePort++
        }
        $assignedPort = $candidatePort
    }

    $listenDirective = ""
    $portDirective = "*:80"
    if ($assignedPort -ne 80) {
        if (-not ($usedPorts -contains $assignedPort)) {
            $listenDirective = "Listen $assignedPort`n"
        }
        $portDirective = "*:80 *:$assignedPort"
        Write-Host "Puerto dedicado asignado para acceso por IP: $assignedPort"
    }

    # Guardar ASSIGNED_PORT en el archivo .env para que Laravel lo reconozca en el Paso 4
    if (Test-Path $envFile) {
        $envContent = Get-Content $envFile -Raw
        if ($envContent -match '(?m)^ASSIGNED_PORT=.*') {
            $envContent = $envContent -replace '(?m)^ASSIGNED_PORT=.*', "ASSIGNED_PORT=$assignedPort"
        } else {
            $envContent += "`nASSIGNED_PORT=$assignedPort`n"
        }
        Set-Content -Path $envFile -Value $envContent -NoNewline
    }

    $rootPath = ($ProjectDir.Replace('\', '/')) + "/public"
    $vhostContent = @"
$listenDirective`define ROOT "$rootPath"
define SITE "$folderName.test"
define SITE3 "$site3"
define SITE4 "$site4"
define SITE5 "$site5"

<VirtualHost $portDirective>
    DocumentRoot "`${ROOT}"
    ServerName `${SITE}
    ServerAlias *.`${SITE}
    <Directory "`${ROOT}">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>

<VirtualHost $portDirective>
    DocumentRoot "`${ROOT}"
    ServerName `${SITE3}
    ServerAlias *.`${SITE3}
    <Directory "`${ROOT}">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>

<VirtualHost $portDirective>
    DocumentRoot "`${ROOT}"
    ServerName `${SITE4}
    ServerAlias *.`${SITE4}
    <Directory "`${ROOT}">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>

<VirtualHost $portDirective>
    DocumentRoot "`${ROOT}"
    ServerName `${SITE5}
    ServerAlias *.`${SITE5}
    <Directory "`${ROOT}">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
"@
    Set-Content -Path "$sitesDir\auto.$folderName.test.conf" -Value $vhostContent
}

# 7. Crear base de datos en MySQL (si ya esta corriendo) y preparar caches de Laravel
$phpExe = "$laragonDir\bin\php\php-8.1.10-Win32-vs16-x64\php.exe"
if (-not (Test-Path $phpExe)) {
    $foundPhp = Get-ChildItem -Path "$laragonDir\bin\php" -Filter "php.exe" -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($foundPhp) { $phpExe = $foundPhp.FullName }
}

if (Test-Path $phpExe) {
    Start-Process -FilePath $phpExe -ArgumentList "-r ""try { `$pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', ''); `$pdo->exec('CREATE DATABASE IF NOT EXISTS \`$cleanDb\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'); } catch (Exception `$e) {}""" -WindowStyle Hidden -Wait
    Start-Process -FilePath $phpExe -ArgumentList "artisan key:generate --force" -WorkingDirectory $ProjectDir -WindowStyle Hidden -Wait
    Start-Process -FilePath $phpExe -ArgumentList "artisan storage:link --force" -WorkingDirectory $ProjectDir -WindowStyle Hidden -Wait
    Start-Process -FilePath $phpExe -ArgumentList "artisan config:clear" -WorkingDirectory $ProjectDir -WindowStyle Hidden -Wait
    Start-Process -FilePath $phpExe -ArgumentList "artisan cache:clear" -WorkingDirectory $ProjectDir -WindowStyle Hidden -Wait
}

# 8. Si Apache ya estaba corriendo (instalacion previa de Laragon), reiniciarlo antes de iniciar Laragon
$existingHttpd = Get-Process -Name "httpd" -ErrorAction SilentlyContinue
if ($existingHttpd) {
    $existingHttpd | Stop-Process -Force -ErrorAction SilentlyContinue
    Start-Sleep -Seconds 1

    $confPath = "$laragonDir\bin\apache\httpd-2.4.54-win64-VS16\conf\httpd.conf"
    if (-not (Test-Path $confPath)) {
        $foundConf = Get-ChildItem -Path "$laragonDir\bin\apache" -Filter "httpd.conf" -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($foundConf) { $confPath = $foundConf.FullName }
    }

    $httpdPath = "$laragonDir\bin\apache\httpd-2.4.54-win64-VS16\bin\httpd.exe"
    if (-not (Test-Path $httpdPath)) {
        $foundHttpd = Get-ChildItem -Path "$laragonDir\bin\apache" -Filter "httpd.exe" -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($foundHttpd) { $httpdPath = $foundHttpd.FullName }
    }

    if (Test-Path $httpdPath) {
        $apacheHome = (Resolve-Path "$httpdPath\..\..").Path
        Start-Process -FilePath $httpdPath -ArgumentList "-f `"$confPath`"" -WorkingDirectory $apacheHome -WindowStyle Hidden
    }
}

Start-Process -FilePath "ipconfig" -ArgumentList "/flushdns" -WindowStyle Hidden -Wait

# 9. Configurar Laragon para iniciar al arrancar Windows (Minimizado) e Iniciar Laragon al FINAL (como v1.10.450)
$laragonExe = "$laragonDir\laragon.exe"
if (Test-Path $laragonExe) {
    $usrDir = "$laragonDir\usr"
    if (-not (Test-Path $usrDir)) { New-Item -ItemType Directory -Path $usrDir -Force | Out-Null }
    $laragonIni = "$usrDir\laragon.ini"

    if (Test-Path $laragonIni) {
        $iniContent = Get-Content $laragonIni -Raw
        if ($iniContent -match '(?m)^RunAtStartup=') { $iniContent = $iniContent -replace '(?m)^RunAtStartup=.*', 'RunAtStartup=-1' } else { $iniContent += "`nRunAtStartup=-1" }
        if ($iniContent -match '(?m)^MinimizeWhenRun=') { $iniContent = $iniContent -replace '(?m)^MinimizeWhenRun=.*', 'MinimizeWhenRun=-1' } else { $iniContent += "`nMinimizeWhenRun=-1" }
        if ($iniContent -match '(?m)^AutoStart=') { $iniContent = $iniContent -replace '(?m)^AutoStart=.*', 'AutoStart=-1' } else { $iniContent += "`nAutoStart=-1" }
        if ($iniContent -match '(?m)^AutoVirtualHosts=') { $iniContent = $iniContent -replace '(?m)^AutoVirtualHosts=.*', 'AutoVirtualHosts=-1' } else { $iniContent += "`nAutoVirtualHosts=-1" }
        Set-Content -Path $laragonIni -Value $iniContent -NoNewline
    } else {
        $defaultIni = "[preferences]`nRunAtStartup=-1`nAutoVirtualHosts=-1`nMinimizeWhenRun=-1`nAutoStart=-1`n"
        Set-Content -Path $laragonIni -Value $defaultIni -NoNewline
    }

    try {
        Set-ItemProperty -Path "HKCU:\Software\Microsoft\Windows\CurrentVersion\Run" -Name "Laragon" -Value """$laragonExe""" -ErrorAction SilentlyContinue
    } catch {}

    $laragonProc = Get-Process -Name "laragon" -ErrorAction SilentlyContinue
    if (-not $laragonProc) {
        Start-Process -FilePath $laragonExe -WindowStyle Minimized
    }
}

# Esperar brevemente (hasta 15s) a que Laragon levante Apache (puerto 80) y MySQL (puerto 3306) sin matar procesos
$dbCreated = $false
for ($attempt = 1; $attempt -le 15; $attempt++) {
    $port80Up = $false
    $port3306Up = $false
    try {
        $t80 = New-Object System.Net.Sockets.TcpClient
        $a80 = $t80.BeginConnect('127.0.0.1', 80, $null, $null)
        if ($a80.AsyncWaitHandle.WaitOne(500, $false)) { $t80.EndConnect($a80); $port80Up = $true }
        $t80.Close()
    } catch {}
    try {
        $t3306 = New-Object System.Net.Sockets.TcpClient
        $a3306 = $t3306.BeginConnect('127.0.0.1', 3306, $null, $null)
        if ($a3306.AsyncWaitHandle.WaitOne(500, $false)) { $t3306.EndConnect($a3306); $port3306Up = $true }
        $t3306.Close()
    } catch {}

    if ($port3306Up -and -not $dbCreated -and (Test-Path $phpExe)) {
        Start-Process -FilePath $phpExe -ArgumentList "-r ""try { `$pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', ''); `$pdo->exec('CREATE DATABASE IF NOT EXISTS \`$cleanDb\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'); } catch (Exception `$e) {}""" -WindowStyle Hidden -Wait
        $dbCreated = $true
    }
    if ($port80Up -and $port3306Up) { break }
    Start-Sleep -Seconds 1
}

# 10. Configurar Tarea Programada de Windows para Respaldo Diario en la Nube (Opción A)
try {
    $batPath = "$ProjectDir\backup_cliente.bat"
    if (Test-Path $batPath) {
        $taskName = "JSPOS_AutoBackup"
        $taskAction = "cmd.exe /c `"$batPath`" --scheduled"
        
        # Intentar registrar la tarea programada como SYSTEM (para ejecucion desatendida a la hora configurada)
        $createSystem = "schtasks /create /tn `"$taskName`" /tr `"$taskAction`" /sc daily /st $BackupTime /f /ru `"SYSTEM`""
        $res = cmd /c $createSystem 2>&1
        if ($LASTEXITCODE -ne 0) {
            # Fallback a cuenta de usuario local sin contraseña obligatoria
            $createUser = "schtasks /create /tn `"$taskName`" /tr `"$taskAction`" /sc daily /st $BackupTime /f"
            cmd /c $createUser 2>&1 | Out-Null
        }

        # Tarea de respaldo al iniciar sesión / encender el equipo (garantiza respaldo si estuvo apagado a la hora programada)
        $taskStartup = "JSPOS_AutoBackup_Startup"
        cmd /c "schtasks /create /tn `"$taskStartup`" /tr `"$taskAction`" /sc onlogon /f" 2>&1 | Out-Null

        Write-Host "Tareas programadas de respaldo configuradas: $taskName ($BackupTime hrs) y $taskStartup (al encender equipo)."
    }
} catch {
    Write-Host "Aviso: No se pudo registrar la tarea de respaldo en el Programador de Tareas."
}

# 11. Abrir puerto 80 en Firewall de Windows para acceso desde red local
try {
    cmd /c "netsh advfirewall firewall show rule name=`"JSPOS Apache HTTP 80`" >nul 2>&1 || netsh advfirewall firewall add rule name=`"JSPOS Apache HTTP 80`" dir=in action=allow protocol=TCP localport=80 >nul 2>&1"
} catch {}

Write-Host "Post-instalacion completada exitosamente para $folderName."
