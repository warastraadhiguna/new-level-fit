param([string]$Serial = 'ZTC8263500065')

$ErrorActionPreference = 'Stop'
if ($Serial -notmatch '^[A-Za-z0-9_-]{1,64}$') { throw 'Serial mesin tidak valid.' }

$name = "Level Fit ADMS $Serial"
$directory = Join-Path $env:LOCALAPPDATA "LevelFit\ADMS\$Serial"
$settings = Get-Content -LiteralPath (Join-Path $directory 'config.json') -Raw | ConvertFrom-Json
if ($settings.Serial -cne $Serial -or !(Test-Path -LiteralPath (Join-Path $directory 'Jalankan-ADMS.ps1'))) {
    throw "Instalasi ADMS $Serial tidak ditemukan untuk akun Windows ini."
}
$task = Get-ScheduledTask -TaskName $name -TaskPath '\'
$launcherName = 'Jalankan-ADMS-Tersembunyi.js'
Copy-Item -LiteralPath (Join-Path $PSScriptRoot $launcherName) -Destination $directory -Force
$launcher = Join-Path $directory $launcherName
$scriptHost = Join-Path $env:SystemRoot 'System32\wscript.exe'
$action = New-ScheduledTaskAction -Execute $scriptHost -Argument "//B //Nologo `"$launcher`""

function Test-Listener {
    $listener = Get-NetTCPConnection -LocalAddress $settings.Bind -LocalPort ([int]$settings.Port) `
        -State Listen -ErrorAction SilentlyContinue
    return [bool]$listener
}

if ($task.State -eq 'Running') {
    Stop-ScheduledTask -TaskName $name -TaskPath '\'
}
for ($attempt = 0; $attempt -lt 10 -and (Test-Listener); $attempt++) {
    Start-Sleep -Seconds 1
}
if (Test-Listener) {
    throw "Port $($settings.Port) masih dipakai. Tutup jendela ADMS lama, lalu ulangi pembaruan."
}

Set-ScheduledTask -TaskName $name -TaskPath '\' -Action $action | Out-Null
try {
    Start-ScheduledTask -TaskName $name -TaskPath '\'
    for ($attempt = 0; $attempt -lt 10 -and !(Test-Listener); $attempt++) {
        Start-Sleep -Seconds 1
    }
    if (!(Test-Listener)) {
        throw "ADMS belum mulai. Periksa $(Join-Path $directory 'adms.log')."
    }
} catch {
    Stop-ScheduledTask -TaskName $name -TaskPath '\' -ErrorAction SilentlyContinue
    Set-ScheduledTask -TaskName $name -TaskPath '\' -Action $task.Actions | Out-Null
    throw
}

Write-Host 'ADMS aktif tanpa jendela terminal. Jendela pembaruan ini boleh ditutup.'
