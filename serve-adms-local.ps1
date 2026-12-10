param(
    [Parameter(Mandatory = $true)][string]$Bind,
    [Parameter(Mandatory = $true)][string]$DeviceIps,
    [string]$Php = 'php',
    [int]$Port = 8081,
    [int]$MasterPort = 8082
)

$ErrorActionPreference = 'Stop'
$phpPath = (Get-Command $Php).Source
$nodePath = (Get-Command node).Source
$listener = Get-NetTCPConnection -LocalPort $Port,$MasterPort -State Listen -ErrorAction SilentlyContinue
if ($listener) {
    throw "Port $Port or $MasterPort is already in use."
}

$tokenBytes = New-Object byte[] 32
$rng = [Security.Cryptography.RandomNumberGenerator]::Create()
try {
    $rng.GetBytes($tokenBytes)
} finally {
    $rng.Dispose()
}
$env:ADMS_BRIDGE_TOKEN = [BitConverter]::ToString($tokenBytes).Replace('-', '')
$env:ADMS_BIND = $Bind
$env:ADMS_DEVICE_IPS = $DeviceIps
$env:ADMS_PORT = "$Port"
$env:ADMS_MASTER_PORT = "$MasterPort"
$env:ADMS_IMPORT_PHP = $phpPath

$master = Start-Process -FilePath $phpPath -ArgumentList '-S',"127.0.0.1:$MasterPort",'-t','public','server.php' `
    -WorkingDirectory $PSScriptRoot -WindowStyle Hidden -PassThru
$bridge = Start-Process -FilePath $nodePath -ArgumentList 'tools/adms-lan-bridge.cjs' `
    -WorkingDirectory $PSScriptRoot -WindowStyle Hidden -PassThru

Write-Output "Master PID $($master.Id), bridge PID $($bridge.Id)"
