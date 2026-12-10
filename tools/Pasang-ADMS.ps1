$ErrorActionPreference = 'Stop'
$node = (Get-Command node -ErrorAction SilentlyContinue).Source
if (!$node) {
    throw 'Node.js belum terpasang atau belum tersedia di PATH.'
}

function Read-Setting([string]$Label, [string]$Default) {
    $value = (Read-Host "$Label [$Default]").Trim()
    if ($value) { return $value }
    return $Default
}

$master = (Read-Host 'Alamat Master, contoh http://192.168.100.39:8000').Trim()
$uri = $null
if (![Uri]::TryCreate($master, [UriKind]::Absolute, [ref]$uri) -or
    $uri.Scheme -notin @('http', 'https') -or $uri.UserInfo -or $uri.AbsolutePath -ne '/' -or $uri.Query -or $uri.Fragment) {
    throw 'Masukkan alamat Master tanpa path, query, atau username/password.'
}
if ($uri.Scheme -eq 'http' -and ($uri.HostNameType -ne [UriHostNameType]::IPv4 -or
    $uri.Host -notmatch '^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)')) {
    throw 'HTTP hanya untuk IP privat di LAN. Gunakan HTTPS untuk VPS.'
}
$bind = Read-Setting 'IP LAN PC kasir' '192.168.100.2'
$device = Read-Setting 'IP LAN mesin absensi' '192.168.100.201'
$serial = Read-Setting 'Serial mesin' 'ZTC8263500065'
$port = Read-Setting 'Port ADMS pada PC kasir' '8081'
$ip = $null
if (![Net.IPAddress]::TryParse($bind, [ref]$ip) -or $ip.ToString() -ne $bind -or
    $ip.AddressFamily -ne 'InterNetwork' -or $bind -eq '0.0.0.0' -or
    !(Get-NetIPAddress -IPAddress $bind -AddressFamily IPv4 -ErrorAction SilentlyContinue)) {
    throw 'IP PC kasir harus merupakan alamat IPv4 yang aktif di PC ini.'
}
if (![Net.IPAddress]::TryParse($device, [ref]$ip) -or $ip.ToString() -ne $device -or
    $ip.AddressFamily -ne 'InterNetwork' -or $device -eq $bind -or $device -eq '0.0.0.0' -or
    $serial -cnotmatch '^[A-Za-z0-9_-]{1,64}$' -or $port -notmatch '^\d{1,5}$' -or
    [int]$port -lt 1 -or [int]$port -gt 65535) {
    throw 'Periksa IP mesin, serial, dan port ADMS.'
}

$token = Read-Host 'Token perangkat dari server Master' -AsSecureString
if ($token.Length -lt 32) {
    throw 'Token perangkat minimal 32 karakter.'
}

$name = "Level Fit ADMS $serial"
$directory = Join-Path $env:LOCALAPPDATA "LevelFit\ADMS\$serial"
$task = Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
$listeners = Get-NetTCPConnection -LocalPort ([int]$port) -State Listen -ErrorAction SilentlyContinue |
    Where-Object { $_.LocalAddress -in @($bind, '0.0.0.0', '::') }
if ($task -and $task.State -eq 'Running') {
    throw "Penerus ini sedang berjalan. Hentikan task '$name' di Task Scheduler sebelum memperbarui."
}
if ($listeners) {
    throw "Port $port sedang digunakan. Hentikan penerima ADMS lama sebelum memasang penerus baru."
}

New-Item -ItemType Directory -Path $directory -Force | Out-Null
Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'adms-lan-bridge.cjs') -Destination $directory -Force
Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'Jalankan-ADMS.ps1') -Destination $directory -Force
Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'Jalankan-ADMS-Tersembunyi.js') -Destination $directory -Force
$settings = @{
    Node = $node
    Master = $uri.GetLeftPart([UriPartial]::Authority)
    Bind = $bind
    Device = $device
    Serial = $serial
    Port = $port
    Token = ConvertFrom-SecureString $token
}
$settings | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $directory 'config.json') -Encoding UTF8

$launcher = Join-Path $directory 'Jalankan-ADMS-Tersembunyi.js'
$scriptHost = Join-Path $env:SystemRoot 'System32\wscript.exe'
$user = [Security.Principal.WindowsIdentity]::GetCurrent().Name
$action = New-ScheduledTaskAction -Execute $scriptHost -Argument "//B //Nologo `"$launcher`""
$trigger = New-ScheduledTaskTrigger -AtLogOn -User $user
$principal = New-ScheduledTaskPrincipal -UserId $user -LogonType Interactive -RunLevel Limited
$options = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -StartWhenAvailable `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1)
Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Principal $principal -Settings $options -Force | Out-Null
Start-ScheduledTask -TaskName $name
Write-Host "Penerus dijadwalkan untuk berjalan saat akun $user login."
Write-Host "Status dan pesan koneksi: $(Join-Path $directory 'adms.log')"
