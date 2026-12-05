; =====================================================================
; SCRIPT DE COMPILACION DE INNO SETUP PARA JSPOS SALES
; Genera el ejecutable 1-Click: Setup_JSPOS_Sales_v1.10.exe
; =====================================================================

#define MyAppName "JSPOS Sales"
#define MyAppVersion "1.10.495"
#define MyAppPublisher "JSPOS Software"
#define MyAppURL "http://jspos-sales.test"
#define MyAppExeName "jspos_launcher.bat"

[Setup]
; Identificador unico de la aplicacion
AppId={{D37E84B2-7A12-4B6E-9C8F-4D2A9B1C3E5F}
AppName={#MyAppName}
AppVersion={#MyAppVersion}
AppPublisher={#MyAppPublisher}
AppPublisherURL={#MyAppURL}
AppSupportURL={#MyAppURL}
AppUpdatesURL={#MyAppURL}

; Ruta de instalacion predeterminada en el cliente
DefaultDirName=C:\laragon\www\jspos-sales
DefaultGroupName={#MyAppName}
DisableProgramGroupPage=yes
DisableDirPage=no
UsePreviousAppDir=no

; Suprimir reinicios solicitados por instaladores secundarios para no interrumpir post-install
RestartIfNeededByRun=no

; Salida del ejecutable compilado
OutputDir=.\output
OutputBaseFilename=Setup_JSPOS_Sales_v1.10.495_r2
SetupIconFile=..\public\favicon.ico
UninstallDisplayIcon={app}\public\favicon.ico
Compression=lzma2/ultra64
SolidCompression=yes
WizardStyle=modern
PrivilegesRequired=admin

[Languages]
Name: "spanish"; MessagesFile: "compiler:Languages\Spanish.isl"

[Tasks]
Name: "desktopicon"; Description: "{cm:CreateDesktopIcon}"; GroupDescription: "{cm:AdditionalIcons}"; Flags: unchecked
Name: "laragon"; Description: "Instalar entorno de servidor web Laragon WAMP"; GroupDescription: "Componentes Adicionales de Servidor y Red:"
Name: "jsvpn"; Description: "Instalar cliente de red segura JSVPN Enterprise"; GroupDescription: "Componentes Adicionales de Servidor y Red:"

[Files]
; Herramientas opcionales y scripts de instalacion (copiados a directorio temporal y eliminados tras instalar)
Source: "tools\laragon-wamp.exe"; DestDir: "{tmp}"; Flags: deleteafterinstall; Tasks: laragon
Source: "tools\JSVPN-Setup.exe"; DestDir: "{tmp}"; Flags: deleteafterinstall; Tasks: jsvpn
Source: "post_install.bat"; DestDir: "{tmp}"; Flags: deleteafterinstall
Source: "setup.ps1"; DestDir: "{tmp}"; Flags: deleteafterinstall
Source: "open_browser.bat"; DestDir: "{tmp}"; Flags: deleteafterinstall

; Copiar UNICAMENTE los archivos de produccion esenciales para el CLIENTE FINAL
; Se excluyen: Clave privada, scripts de desarrollo, carpetas de instalador, apps moviles .apk, logs y archivos temporales
Source: "..\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs; Excludes: "*\.git\*,*\.idea\*,*\.vscode\*,*build\*,*.dart_tool\*,*.gradle\*,*storage\logs\*,*storage\framework\cache\*,*storage\framework\sessions\*,*storage\framework\views\*,*storage\debugbar\*,*storage\installed*,*storage\app\client_id.txt*,*storage\app\backups\*,*storage\app\backup-temp\*,*storage\app\livewire-tmp\*,*storage\app\temp\*,*storage\app\public\*,*public\storage\*,*whatsapp-api\sessions\*,*whatsapp-api\.puppeteer_cache*,*whatsapp-api\.wwebjs_cache*,*whatsapp-api\storage*,*whatsapp-api\uploads*,*whatsapp-api\*.log,*installer\*,*mobile_app\*,*mobile_vip_app\*,*private_key.pem*,*generate_keys.php*,*google-drive-key.json*,*DATOS_SERVIDOR_Y_ECOSISTEMA*,*CONTEXTO_IA.md*,*directives*,*fix_all*,*fix_score*,*GUIA_*.md*,*INSTALLATION_GUIDE.md*,*plan_modulos_saas.md*,*scratch_*,*.apk,*.sql,*.zip,*.tmp,*.log,*.env,*.pem.backup,*reset_system*,*finalizar_instalacion.bat*"

[Dirs]
Name: "{app}\storage\framework\sessions"
Name: "{app}\storage\framework\views"
Name: "{app}\storage\framework\cache\data"
Name: "{app}\storage\logs"
Name: "{app}\bootstrap\cache"

[Icons]
Name: "{group}\{#MyAppName}"; Filename: "{app}\public\favicon.ico"; Comment: "Abrir JSPOS Sales"; Parameters: "{#MyAppURL}"
Name: "{autodesktop}\{#MyAppName}"; Filename: "chrome.exe"; Parameters: "--app={#MyAppURL}"; IconFilename: "{app}\public\favicon.ico"; Tasks: desktopicon

[Run]
; Instalacion silenciosa sin reinicio obligado de herramientas adicionales
Filename: "{tmp}\laragon-wamp.exe"; Parameters: "/SILENT /NORESTART /SUPPRESSMSGBOXES"; Tasks: laragon; Flags: runhidden waituntilterminated; StatusMsg: "Instalando entorno Laragon WAMP..."
Filename: "{tmp}\JSVPN-Setup.exe"; Parameters: "/VERYSILENT /NORESTART /SUPPRESSMSGBOXES"; Tasks: jsvpn; Flags: runhidden waituntilterminated; StatusMsg: "Instalando cliente seguro JSVPN Enterprise..."

; Ejecutar el script post_install.bat desde la carpeta temporal (configura Apache, MySQL, BD, migraciones y abre el navegador)
Filename: "{tmp}\post_install.bat"; Parameters: """{app}"" ""{code:GetBackupTime}"" ""{code:GetVpsUrl}"" ""{code:GetVpsToken}"""; Flags: runhidden waituntilterminated; StatusMsg: "Configurando base de datos, servidor Apache y servicios en segundo plano..."

[Code]
var
  ConfigPage: TInputQueryWizardPage;

procedure InitializeWizard;
begin
  ConfigPage := CreateInputQueryPage(
    wpSelectTasks,
    'Configuración Opcional (Respaldo y Portal Web)',
    'Personaliza la hora del respaldo diario y, si aplica, la conexión al Portal Web de Pedidos.',
    'Si este cliente es solo POS local (sin Portal Web), deja URL y Token en blanco y haz clic en Siguiente.'
  );
  ConfigPage.Add('Hora del respaldo diario automático (formato 24h HH:MM):', False);
  ConfigPage.Add('URL del Portal Web de Pedidos (opcional, ej. https://pedidos.cliente.com):', False);
  ConfigPage.Add('Token de Sincronización del Portal Web (opcional):', False);

  ConfigPage.Values[0] := '20:00';
  ConfigPage.Values[1] := '';
  ConfigPage.Values[2] := '';
end;

function GetBackupTime(Param: String): String;
var
  Val: String;
begin
  Val := Trim(ConfigPage.Values[0]);
  if (Length(Val) = 5) and (Val[3] = ':') then
    Result := Val
  else
    Result := '20:00';
end;

function GetVpsUrl(Param: String): String;
begin
  Result := Trim(ConfigPage.Values[1]);
end;

function GetVpsToken(Param: String): String;
begin
  Result := Trim(ConfigPage.Values[2]);
end;
