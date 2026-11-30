<#
  AK DataHub — Windows end-to-end verification (runs on a GitHub-hosted Windows runner).

  Exercises the REAL built artifacts:
    silent install v1.0.0 → files / shortcuts / Run key
    installed EXE pairs with a live AK DataHub website (PHP + MySQL on this runner)
    credentials land in Windows Credential Manager, not on disk
    agent processes an extraction job → results stored by the website
    GUI screenshot (real desktop capture)
    website-triggered self-update to v1.0.1 (download → SHA-256 + Ed25519 verify → separate updater → silent install → relaunch)
    updater refuses a tampered installer and a wrong-key signature
    updater rolls back when a (correctly signed) installer fails
    credential wipe + silent uninstall → files and Run key removed

  Every check is written to evidence\windows-e2e-results.json; screenshots/logs go to evidence\.
#>
param(
    [Parameter(Mandatory)] [string]$WebDir,
    [Parameter(Mandatory)] [string]$V100Dir,
    [Parameter(Mandatory)] [string]$V101Dir,
    [Parameter(Mandatory)] [string]$FailInstaller,
    [Parameter(Mandatory)] [string]$TestKey,
    [Parameter(Mandatory)] [string]$DesktopDir,
    [Parameter(Mandatory)] [string]$Evidence,
    [string]$Server = "http://127.0.0.1:8099"
)
$ErrorActionPreference = "Continue"
New-Item -ItemType Directory -Force -Path $Evidence | Out-Null
$Results = [System.Collections.Generic.List[object]]::new()
$Cli = Join-Path (Split-Path $WebDir -Parent) "ci\akdh-cli.php"
$DeviceName = "WIN-CI-$env:GITHUB_RUN_ID"

function Check([string]$Name, [bool]$Ok, [string]$Detail = "") {
    $Results.Add([pscustomobject]@{ check = $Name; result = $(if ($Ok) { "PASS" } else { "FAIL" }); detail = $Detail; at = (Get-Date).ToString("s") })
    $color = if ($Ok) { "Green" } else { "Red" }
    Write-Host ("[{0}] {1} {2}" -f $(if ($Ok) { "PASS" } else { "FAIL" }), $Name, $Detail) -ForegroundColor $color
}
function Invoke-Akdh([string[]]$CliArgs) {
    $raw = & php $Cli @CliArgs 2>&1 | Out-String
    try { return $raw | ConvertFrom-Json } catch { Write-Host "CLI output: $raw"; return $null }
}
function WaitFor([scriptblock]$Cond, [int]$Seconds = 120, [int]$Every = 3) {
    $deadline = (Get-Date).AddSeconds($Seconds)
    while ((Get-Date) -lt $deadline) { if (& $Cond) { return $true }; Start-Sleep -Seconds $Every }
    return $false
}
function Screenshot([string]$Name) {
    try {
        Add-Type -AssemblyName System.Windows.Forms, System.Drawing
        $b = [System.Windows.Forms.Screen]::PrimaryScreen.Bounds
        $bmp = New-Object System.Drawing.Bitmap $b.Width, $b.Height
        $g = [System.Drawing.Graphics]::FromImage($bmp)
        $g.CopyFromScreen($b.Location, [System.Drawing.Point]::Empty, $b.Size)
        $path = Join-Path $Evidence "$Name.png"
        $bmp.Save($path, [System.Drawing.Imaging.ImageFormat]::Png)
        $g.Dispose(); $bmp.Dispose()
        return $path
    } catch { Write-Host "screenshot failed: $_"; return $null }
}
function SigOf([string]$Dir) { Get-Content (Get-ChildItem $Dir -Filter *.sig.json | Select-Object -First 1).FullName -Raw | ConvertFrom-Json }
function AgentProcs { Get-Process -Name AKDataHubAgent -ErrorAction SilentlyContinue }
function StopAgents { AgentProcs | Stop-Process -Force -ErrorAction SilentlyContinue; Start-Sleep 2 }

# The web server must be started in THIS step: GitHub's Windows runner terminates
# processes created by a step when that step ends.
$phpLog = Join-Path $Evidence "php-server.log"
$phpProc = Start-Process php -ArgumentList '-S', '127.0.0.1:8099', '-t', 'public', 'public/index.php' -WorkingDirectory $WebDir -RedirectStandardError $phpLog -RedirectStandardOutput (Join-Path $Evidence "php-server-out.log") -PassThru
$up = WaitFor { try { (Invoke-WebRequest "$Server/health" -UseBasicParsing -TimeoutSec 5).StatusCode -eq 200 } catch { $false } } 30 1
Check "Website running on this Windows runner (/health 200)" $up "pid $($phpProc.Id)"

$os = Get-CimInstance Win32_OperatingSystem
Check "Runner operating system recorded" $true ("{0} build {1}" -f $os.Caption, $os.BuildNumber)

# ---------------------------------------------------------------- install v1.0.0
$setup100 = (Get-ChildItem $V100Dir -Filter "AKDataHubAgentSetup-*.exe" | Select-Object -First 1).FullName
$p = Start-Process $setup100 -ArgumentList '/VERYSILENT', '/SUPPRESSMSGBOXES', '/NORESTART', '/TASKS="startup"', "/LOG=`"$Evidence\install-1.0.0.log`"" -Wait -PassThru
Check "Silent install v1.0.0 exit code 0" ($p.ExitCode -eq 0) "exit $($p.ExitCode)"
$AppDir = @("$env:LOCALAPPDATA\Programs\AKDataHub", "$env:ProgramFiles\AKDataHub", "${env:ProgramFiles(x86)}\AKDataHub") | Where-Object { Test-Path "$_\AKDataHubAgent.exe" } | Select-Object -First 1
Check "Agent EXE installed" ([bool]$AppDir) "$AppDir"
Check "Updater EXE installed separately" (Test-Path "$AppDir\akdh_updater.exe")
Check "version.txt = 1.0.0" ((Get-Content "$AppDir\version.txt" -Raw).Trim() -eq "1.0.0")
$run = (Get-ItemProperty "HKCU:\Software\Microsoft\Windows\CurrentVersion\Run" -ErrorAction SilentlyContinue).PSObject.Properties | Where-Object { $_.Value -like "*AKDataHubAgent.exe*" }
Check "Start-with-Windows Run key created" ([bool]$run) "$($run.Value)"
$lnk = Get-ChildItem "$env:APPDATA\Microsoft\Windows\Start Menu\Programs" -Recurse -Filter "*AK DataHub*.lnk" -ErrorAction SilentlyContinue
Check "Start menu shortcut created" ([bool]$lnk) ($lnk.Name -join ", ")
Get-ChildItem $AppDir | Select-Object Name, Length, LastWriteTime | Format-Table -AutoSize | Out-String | Set-Content "$Evidence\installed-files-1.0.0.txt"
StopAgents  # Inno [Run] is skipped when silent; make sure nothing auto-started

# ---------------------------------------------------------------- pair the installed EXE
$code = (Invoke-Akdh @("pair-code")).code
Check "Pairing code generated by website" ([bool]$code)
$agent = Start-Process "$AppDir\AKDataHubAgent.exe" -ArgumentList "--pair", $code, "--server", $Server, "--name", $DeviceName, "--headless" -PassThru
$online = WaitFor { $d = Invoke-Akdh @("device", $DeviceName); $d -and $d.status -eq "online" } 90
$d = Invoke-Akdh @("device", $DeviceName)
Check "Installed EXE paired and is online on the website" $online ("status=$($d.status) version=$($d.agent_version) os=$($d.os)")
$creds = (cmdkey /list) -join "`n"
Check "Device credentials stored in Windows Credential Manager" ($creds -match "AKDataHub") ""
$cfg = Get-ChildItem "$env:APPDATA\AKDataHub" -Recurse -File -ErrorAction SilentlyContinue
$leak = $cfg | Where-Object { $_.Extension -in ".json", ".log", ".txt" } | Select-String -Pattern "akda_|akdf_|signing_secret`"\s*:\s*`"[A-Za-z0-9+/=]{20,}" -List
Check "No tokens or signing secret written to disk" (-not $leak) (($leak | ForEach-Object { $_.Path }) -join ", ")

# ---------------------------------------------------------------- job processing
$job = Invoke-Akdh @("create-job", $DeviceName, "120", "", "Gujarat")
Check "Extraction job created for the device" ($job.total -gt 0) "job $($job.id), $($job.total) records"
$done = WaitFor { (Invoke-Akdh @("job", "$($job.id)")).status -eq "completed" } 180
$j = Invoke-Akdh @("job", "$($job.id)")
Check "Windows agent processed the job to completion" $done ("status=$($j.status) processed=$($j.processed_records)/$($j.total_records) failed=$($j.failed_records) duplicates=$($j.duplicate_records)")
$rec = Invoke-Akdh @("records-by-device", $DeviceName)
Check "Results stored on the website, attributed to the Windows device" ($rec.count -gt 0 -and $rec.count -eq ($j.total_records - $j.failed_records)) "records=$($rec.count)"
Invoke-Akdh @("job-logs", "$($job.id)") | ConvertTo-Json -Depth 5 | Set-Content "$Evidence\job-log.json"
$dataDir = "$env:APPDATA\AKDataHub"
$bizOnDisk = Get-ChildItem $dataDir -Recurse -File -ErrorAction SilentlyContinue | Select-String -Pattern "\.example\.com|555\d\d \d{5}" -List
Check "No business records persisted on the desktop" (-not $bizOnDisk) (($bizOnDisk | ForEach-Object { $_.Path }) -join ", ")

# ---------------------------------------------------------------- GUI screenshot
StopAgents
$gui = Start-Process "$AppDir\AKDataHubAgent.exe" -PassThru
Start-Sleep -Seconds 20
$shot = Screenshot "agent-gui-1.0.0"
Check "Agent GUI running (screenshot captured)" (($null -ne (AgentProcs)) -and [bool]$shot) "$shot"

# ---------------------------------------------------------------- website-triggered self-update to 1.0.1
$sig101 = SigOf $V101Dir
$setup101 = (Get-ChildItem $V101Dir -Filter "AKDataHubAgentSetup-*.exe" | Select-Object -First 1)
$dl = Join-Path $WebDir "public\agent-dl"
New-Item -ItemType Directory -Force -Path $dl | Out-Null
Copy-Item $setup101.FullName $dl
Invoke-Akdh @("publish-agent-release", "1.0.1", "$Server/agent-dl/$($setup101.Name)", $sig101.sha256, $sig101.signature) | Out-Null
$cmd = Invoke-Akdh @("command", $DeviceName, "check_update")
$acked = WaitFor { (Invoke-Akdh @("command-status", "$($cmd.id)")).status -in "done", "failed" } 120
$cs = Invoke-Akdh @("command-status", "$($cmd.id)")
Check "Agent acknowledged check_update command" ($acked -and $cs.status -eq "done") "$($cs.status): $($cs.message)"
$updated = WaitFor { (Test-Path "$AppDir\version.txt") -and ((Get-Content "$AppDir\version.txt" -Raw).Trim() -eq "1.0.1") } 240 5
Check "Self-update installed v1.0.1 (version.txt)" $updated ((Get-Content "$AppDir\version.txt" -Raw -ErrorAction SilentlyContinue))
$reported = WaitFor { (Invoke-Akdh @("device", $DeviceName)).agent_version -eq "1.0.1" } 180 5
Check "Relaunched agent reports v1.0.1 to the website" $reported ("agent_version=" + (Invoke-Akdh @("device", $DeviceName)).agent_version)
Start-Sleep 5
Screenshot "agent-gui-after-update-1.0.1" | Out-Null
$hist = "$env:APPDATA\AKDataHub\update_history.json"
if (Test-Path $hist) { Copy-Item $hist "$Evidence\update_history-after-selfupdate.json" }
Check "Update history recorded success" ((Test-Path $hist) -and ((Get-Content $hist -Raw) -match '"success"|"ok"|"installed"|1\.0\.1')) ""

# ---------------------------------------------------------------- updater negative tests (direct, separate updater EXE)
StopAgents
$verBefore = (Get-Content "$AppDir\version.txt" -Raw).Trim()
$upd = Join-Path $env:RUNNER_TEMP "akdh_updater_test.exe"
Copy-Item "$AppDir\akdh_updater.exe" $upd -Force
$tampered = Join-Path $env:RUNNER_TEMP "tampered-setup.exe"
Copy-Item $setup101.FullName $tampered -Force
Add-Content -Path $tampered -Value "tamper" -NoNewline
$r = Start-Process $upd -ArgumentList "--installer", "`"$tampered`"", "--sha256", $sig101.sha256, "--signature", $sig101.signature, "--pid", "0", "--app-dir", "`"$AppDir`"", "--expected-version", "1.0.1", "--no-relaunch" -Wait -PassThru
Check "Updater refuses tampered installer (SHA-256 mismatch)" ($r.ExitCode -ne 0 -and (Get-Content "$AppDir\version.txt" -Raw).Trim() -eq $verBefore) "exit $($r.ExitCode), version stays $verBefore"
$wrongKey = Join-Path $env:RUNNER_TEMP "wrong_key.pem"
python "$DesktopDir\tools\gen_keypair.py" --out $wrongKey | Out-Null
$wrongSig = (python "$DesktopDir\tools\sign_release.py" --key $wrongKey --file $setup101.FullName | ConvertFrom-Json).signature
$r = Start-Process $upd -ArgumentList "--installer", "`"$($setup101.FullName)`"", "--sha256", $sig101.sha256, "--signature", $wrongSig, "--pid", "0", "--app-dir", "`"$AppDir`"", "--expected-version", "1.0.1", "--no-relaunch" -Wait -PassThru
Check "Updater refuses signature from an untrusted key" ($r.ExitCode -ne 0) "exit $($r.ExitCode)"
Remove-Item $wrongKey -Force

# ---------------------------------------------------------------- rollback: correctly signed installer that fails
$failSig = python "$DesktopDir\tools\sign_release.py" --key $TestKey --file $FailInstaller | ConvertFrom-Json
$before = (Get-FileHash "$AppDir\AKDataHubAgent.exe").Hash
$r = Start-Process $upd -ArgumentList "--installer", "`"$FailInstaller`"", "--sha256", $failSig.sha256, "--signature", $failSig.signature, "--pid", "0", "--app-dir", "`"$AppDir`"", "--expected-version", "1.0.2", "--from-version", "1.0.1", "--no-relaunch" -Wait -PassThru
$after = if (Test-Path "$AppDir\AKDataHubAgent.exe") { (Get-FileHash "$AppDir\AKDataHubAgent.exe").Hash } else { "" }
Check "Failed install is rolled back (agent intact, version unchanged)" ($r.ExitCode -ne 0 -and $after -eq $before -and (Get-Content "$AppDir\version.txt" -Raw).Trim() -eq $verBefore) "exit $($r.ExitCode), version $verBefore"
if (Test-Path $hist) { Copy-Item $hist "$Evidence\update_history-final.json" }
Check "Rollback recorded in update history" ((Test-Path $hist) -and ((Get-Content $hist -Raw) -match 'roll')) ""

# ---------------------------------------------------------------- wipe credentials + uninstall
$w = Start-Process "$AppDir\AKDataHubAgent.exe" -ArgumentList "--wipe-credentials" -Wait -PassThru
$creds = (cmdkey /list) -join "`n"
Check "--wipe-credentials removes Credential Manager entries" (-not ($creds -match "AKDataHub")) "exit $($w.ExitCode)"
Copy-Item "$env:APPDATA\AKDataHub\logs\*" $Evidence -ErrorAction SilentlyContinue
$unins = Get-ChildItem $AppDir -Filter "unins*.exe" | Select-Object -First 1
$u = Start-Process $unins.FullName -ArgumentList "/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART" -Wait -PassThru
Start-Sleep 5
Check "Silent uninstall exit code 0" ($u.ExitCode -eq 0) "exit $($u.ExitCode)"
Check "Program files removed" (-not (Test-Path "$AppDir\AKDataHubAgent.exe"))
$run = (Get-ItemProperty "HKCU:\Software\Microsoft\Windows\CurrentVersion\Run" -ErrorAction SilentlyContinue).PSObject.Properties | Where-Object { $_.Value -like "*AKDataHubAgent.exe*" }
Check "Run key removed by uninstaller" (-not $run)

# ---------------------------------------------------------------- website database integrity after all agent activity
$int = Invoke-Akdh @("integrity")
$int | ConvertTo-Json -Depth 6 | Set-Content "$Evidence\db-integrity.json"
Check "Website database integrity after agent activity" ([bool]$int.ok) ("fks=$($int.foreign_keys_checked) orphans=$(($int.orphans | ConvertTo-Json -Compress)) records=$($int.counts.business_records)")

# ---------------------------------------------------------------- report
Invoke-Akdh @("heartbeats", $DeviceName) | ConvertTo-Json -Depth 5 | Set-Content "$Evidence\heartbeats.json"
$Results | ConvertTo-Json -Depth 4 | Set-Content "$Evidence\windows-e2e-results.json"
$failed = @($Results | Where-Object { $_.result -eq "FAIL" })
Write-Host ("{0}/{1} checks passed" -f ($Results.Count - $failed.Count), $Results.Count)
if ($failed.Count) { exit 1 }
