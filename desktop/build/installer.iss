; Inno Setup 6.3+ script for the AK DataHub Desktop Agent.
;   ISCC.exe /DAppVersion=1.0.0 build\installer.iss
; Expects the PyInstaller output in ..\dist (see build.ps1):
;   dist\AKDataHubAgent\AKDataHubAgent.exe (+ _internal\)
;   dist\akdh_updater.exe
;   dist\version.txt

#ifndef AppVersion
  #define AppVersion "1.0.0"
#endif
#define AppName "AK DataHub Desktop Agent"
#define AppPublisher "AKDWK"
#define AppURL "https://datahub.akdwk.in"
#define AppExe "AKDataHubAgent.exe"
#define UpdaterExe "akdh_updater.exe"
#define RunKey "Software\Microsoft\Windows\CurrentVersion\Run"
#define RunValue "AKDataHubAgent"

[Setup]
AppId={{6B1F3C2E-8D4A-4E7B-9A51-3C2D7E5F9A10}
AppName={#AppName}
AppVersion={#AppVersion}
AppVerName={#AppName} {#AppVersion}
AppPublisher={#AppPublisher}
AppPublisherURL={#AppURL}
AppSupportURL={#AppURL}
AppUpdatesURL={#AppURL}
VersionInfoVersion={#AppVersion}
VersionInfoCompany={#AppPublisher}
VersionInfoProductName={#AppName}
DefaultDirName={autopf}\AKDataHub
DefaultGroupName={#AppName}
DisableProgramGroupPage=yes
; Per-user install by default (no UAC, silent self-updates); the user may
; choose an all-users install in the dialog. Updates reuse the previous mode.
PrivilegesRequired=lowest
PrivilegesRequiredOverridesAllowed=dialog commandline
UsePreviousPrivileges=yes
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0
OutputDir=..\dist\installer
OutputBaseFilename=AKDataHubAgentSetup-{#AppVersion}
SetupIconFile=..\assets\icon.ico
UninstallDisplayIcon={app}\{#AppExe}
UninstallDisplayName={#AppName}
Compression=lzma2/max
SolidCompression=yes
WizardStyle=modern
CloseApplications=force
RestartApplications=no
SetupLogging=yes

[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "{cm:CreateDesktopIcon}"; GroupDescription: "{cm:AdditionalIcons}"; Flags: unchecked
Name: "startup"; Description: "Start AK DataHub Desktop Agent with Windows"; GroupDescription: "Startup:"

[Files]
Source: "..\dist\AKDataHubAgent\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "..\dist\{#UpdaterExe}"; DestDir: "{app}"; Flags: ignoreversion
Source: "..\dist\version.txt"; DestDir: "{app}"; Flags: ignoreversion

[InstallDelete]
; drop stale PyInstaller libraries from older versions
Type: filesandordirs; Name: "{app}\_internal"

[Icons]
Name: "{group}\{#AppName}"; Filename: "{app}\{#AppExe}"
Name: "{group}\Uninstall {#AppName}"; Filename: "{uninstallexe}"
Name: "{autodesktop}\{#AppName}"; Filename: "{app}\{#AppExe}"; Tasks: desktopicon

[Registry]
Root: HKCU; Subkey: "{#RunKey}"; ValueType: string; ValueName: "{#RunValue}"; \
  ValueData: """{app}\{#AppExe}"" --minimized"; Flags: uninsdeletevalue; Tasks: startup

[Run]
Filename: "{app}\{#AppExe}"; Description: "{cm:LaunchProgram,{#AppName}}"; Flags: nowait postinstall skipifsilent

[UninstallDelete]
; rollback copy created by the updater
Type: filesandordirs; Name: "{app}.bak"

[Code]
procedure StopAgent();
var
  ResultCode: Integer;
begin
  Exec(ExpandConstant('{sys}\taskkill.exe'), '/F /T /IM {#AppExe}', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
end;

procedure CurStepChanged(CurStep: TSetupStep);
begin
  if (CurStep = ssPostInstall) and (not WizardIsTaskSelected('startup')) and (not WizardSilent) then
    { the user explicitly unticked "start with Windows" on an interactive install }
    RegDeleteValue(HKEY_CURRENT_USER, '{#RunKey}', '{#RunValue}');
end;

procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var
  ResultCode: Integer;
begin
  if CurUninstallStep = usUninstall then
  begin
    StopAgent();
    { the agent may have written the Run value itself (Settings > Start with Windows) }
    RegDeleteValue(HKEY_CURRENT_USER, '{#RunKey}', '{#RunValue}');
    if not UninstallSilent then
    begin
      if MsgBox('Delete the stored device credentials from Windows Credential Manager?' + #13#10 + #13#10 +
                'Choose Yes unless you plan to reinstall and keep this device paired.',
                mbConfirmation, MB_YESNO) = IDYES then
        Exec(ExpandConstant('{app}\{#AppExe}'), '--wipe-credentials', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
      if MsgBox('Also delete settings, logs and update history (' + ExpandConstant('{userappdata}') + '\AKDataHub)?',
                mbConfirmation, MB_YESNO) = IDYES then
        DelTree(ExpandConstant('{userappdata}\AKDataHub'), True, True, True);
    end;
  end;
end;
