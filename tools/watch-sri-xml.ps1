<#
.SYNOPSIS
  Sincronizador automático de facturas XML del SRI Ecuador -> Web Avícola Diloch.
.DESCRIPTION
  Vigila una carpeta local en la PC de Caja donde tu sistema de facturación guarda los .xml
  del SRI. Cada XML nuevo se envía automáticamente por HTTPS a api/sri_webhook.php y se
  mueve a la subcarpeta "procesados" (o "errores" si no tiene cliente asociado).
.EXAMPLE
  powershell -ExecutionPolicy Bypass -File .\tools\watch-sri-xml.ps1 `
    -WatchFolder "C:\FacturasSRI\XML" `
    -WebhookUrl "https://avicoladilochec.com/api/sri_webhook.php" `
    -ApiKey "TU_CLAVE_SECRETA_DE_CONFIG_PHP" `
    -BranchId 1
#>

param(
  [Parameter(Mandatory = $true)]
  [string]$WatchFolder,

  [Parameter(Mandatory = $true)]
  [string]$WebhookUrl,

  [Parameter(Mandatory = $true)]
  [string]$ApiKey,

  [int]$BranchId = 1,

  [int]$PollSeconds = 3
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path $WatchFolder)) {
  throw "La carpeta '$WatchFolder' no existe."
}

$doneDir = Join-Path $WatchFolder 'procesados'
$errDir  = Join-Path $WatchFolder 'errores'
New-Item -ItemType Directory -Force -Path $doneDir, $errDir | Out-Null

Write-Host "Vigilando XML del SRI en: $WatchFolder -> $WebhookUrl (Sucursal #$BranchId)" -ForegroundColor Green
Write-Host "Presiona Ctrl+C para detener." -ForegroundColor Yellow

while ($true) {
  $files = Get-ChildItem -Path $WatchFolder -Filter '*.xml' -File | Sort-Object LastWriteTime
  foreach ($file in $files) {
    try {
      $xmlText = [IO.File]::ReadAllText($file.FullName, [System.Text.Encoding]::UTF8)
      $payload = @{
        branchId = $BranchId
        xml      = $xmlText
      } | ConvertTo-Json -Depth 4 -Compress

      $headers = @{
        'Content-Type' = 'application/json; charset=utf-8'
        'X-API-Key'    = $ApiKey
      }

      $resp = Invoke-RestMethod -Uri $WebhookUrl -Method Post -Headers $headers -Body ([System.Text.Encoding]::UTF8.GetBytes($payload)) -TimeoutSec 20
      Write-Host "[OK] $($file.Name) -> Factura $($resp.invoiceNumber) | Cliente $($resp.accountCode) | +$($resp.pointsAwarded) pt" -ForegroundColor Cyan
      Move-Item -Force -Path $file.FullName -Destination (Join-Path $doneDir $file.Name)
    } catch {
      Write-Warning "[PENDIENTE/ERROR] $($file.Name): $($_.Exception.Message)"
      Move-Item -Force -Path $file.FullName -Destination (Join-Path $errDir $file.Name)
    }
  }
  Start-Sleep -Seconds $PollSeconds
}
