$ErrorActionPreference = 'Stop'
$log = Join-Path $PSScriptRoot 'adms.log'
try {
    $settings = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'config.json') -Raw | ConvertFrom-Json
    $secret = ConvertTo-SecureString $settings.Token
    $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
    try {
        $env:ADMS_BRIDGE_TOKEN = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    } finally {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
    }
    $env:ADMS_MASTER_URL = $settings.Master
    $env:ADMS_BIND = $settings.Bind
    $env:ADMS_DEVICE_IPS = $settings.Device
    $env:ADMS_DEVICE_SERIAL = $settings.Serial
    $env:ADMS_PORT = $settings.Port
    $ErrorActionPreference = 'Continue'
    & $settings.Node (Join-Path $PSScriptRoot 'adms-lan-bridge.cjs') 2>&1 | ForEach-Object {
        if ((Test-Path -LiteralPath $log) -and (Get-Item -LiteralPath $log).Length -ge 1MB) {
            Move-Item -LiteralPath $log -Destination "$log.1" -Force
        }
        Add-Content -LiteralPath $log -Value "$_"
    }
    exit $LASTEXITCODE
} catch {
    Add-Content -LiteralPath $log -Value $_.Exception.Message
    exit 1
}
