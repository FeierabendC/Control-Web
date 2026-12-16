<?php
/**
 * Impresión raw a impresora Windows (Zebra local).
 */
if (!defined('ETIQUETAS_PRINT')) {
    define('ETIQUETAS_PRINT', 1);
}

/** Nombre exacto en Windows (Get-Printer). */
function etiquetas_printer_name(): string
{
    $cfg = __DIR__ . '/etiquetas_config.php';
    if (is_readable($cfg)) {
        $c = include $cfg;
        if (is_array($c) && !empty($c['printer'])) {
            return (string)$c['printer'];
        }
    }
    return 'ZDesigner GC420d (EPL)';
}

/**
 * Detecta si la impresora está instalada y disponible (no offline / error).
 * @return array{ok:bool, printer:string, status:string, detail:string}
 */
function etiquetas_printer_status(?string $printer = null): array
{
    $printer = $printer ?: etiquetas_printer_name();
    $ps = <<<'PS'
param([string]$Name)
$ErrorActionPreference = 'Stop'
try {
  $p = Get-Printer -Name $Name -ErrorAction Stop
} catch {
  Write-Output ('MISSING|' + $_.Exception.Message)
  exit 0
}
$st = [string]$p.PrinterStatus
$off = [bool]$p.WorkOffline
$port = [string]$p.PortName
$ok = (-not $off) -and ($st -eq 'Normal' -or $st -eq '0')
# Algunos drivers marcan Idle/Printing como OK
if (-not $ok -and -not $off -and $st -match '^(Idle|Printing|WarmingUp|Normal)$') { $ok = $true }
# PrinterStatus sigue en Normal aunque el USB esté desenchufado: mirar el dispositivo físico
$present = 'na'
if ($port -like 'USB*') {
  $dev = Get-PnpDevice -Class Printer -ErrorAction SilentlyContinue | Where-Object { $_.InstanceId -like ('*&' + $port) } | Select-Object -First 1
  if ($dev) {
    $ip = Get-PnpDeviceProperty -InstanceId $dev.InstanceId -KeyName 'DEVPKEY_Device_IsPresent' -ErrorAction SilentlyContinue
    $present = if ($ip -and $ip.Data) { 'si' } else { 'no' }
    if ($present -eq 'no') {
      $ok = $false
      $rm = Get-PnpDeviceProperty -InstanceId $dev.InstanceId -KeyName 'DEVPKEY_Device_LastRemovalDate' -ErrorAction SilentlyContinue
      if ($rm -and $rm.Data) { $present = 'no desde ' + ([datetime]$rm.Data).ToString('dd/MM HH:mm') }
    }
  }
}
$jobs = @(Get-PrintJob -PrinterName $Name -ErrorAction SilentlyContinue)
$oldest = ''
if ($jobs.Count -gt 0) { $oldest = ($jobs | Sort-Object SubmittedTime | Select-Object -First 1).SubmittedTime.ToString('dd/MM HH:mm') }
$flag = if ($ok) { 'OK' } else { 'BAD' }
Write-Output ($flag + '|' + $st + '|' + $off + '|' + $port + '|' + $present + '|' + $jobs.Count + '|' + $oldest)
PS;

    $psFile = tempnam(sys_get_temp_dir(), 'prn') . '.ps1';
    file_put_contents($psFile, $ps);
    $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -File '
        . escapeshellarg($psFile)
        . ' -Name ' . escapeshellarg($printer);
    $out = [];
    $code = 0;
    exec($cmd . ' 2>&1', $out, $code);
    @unlink($psFile);

    $line = trim(implode("\n", $out));
    if ($line === '' || $code !== 0) {
        return [
            'ok' => false,
            'printer' => $printer,
            'status' => 'error',
            'detail' => $line !== '' ? $line : 'No se pudo consultar la impresora.',
        ];
    }

    $parts = explode('|', $line, 7);
    $flag = strtoupper((string)($parts[0] ?? ''));
    if ($flag === 'MISSING') {
        return [
            'ok' => false,
            'printer' => $printer,
            'status' => 'no_encontrada',
            'detail' => 'No está instalada o no aparece en Windows.',
        ];
    }

    $st = (string)($parts[1] ?? '');
    $offline = strtolower((string)($parts[2] ?? '')) === 'true';
    $port = (string)($parts[3] ?? '');
    $present = (string)($parts[4] ?? 'na');
    $jobs = (int)($parts[5] ?? 0);
    $oldest = (string)($parts[6] ?? '');
    $ok = ($flag === 'OK');

    $detalle = [];
    if (strpos($present, 'no') === 0) {
        $desde = trim(substr($present, 2));
        $detalle[] = 'Windows no detecta la impresora en ' . $port . ($desde !== '' ? ' (' . $desde . ')' : '')
            . ': revisar que esté prendida y con el USB enchufado en este servidor';
    } elseif ($offline) {
        $detalle[] = 'Marcada "Usar impresora sin conexión" en Windows';
    } else {
        $detalle[] = $st . ' · puerto ' . $port . ($present === 'si' ? ' · USB detectado' : '');
    }
    if ($jobs > 0) {
        $detalle[] = $jobs . ' trabajo(s) esperando en la cola desde ' . $oldest
            . ($ok ? ' (si no salen, la impresora no está recibiendo)' : ' (se imprimen solos al reconectarla)');
    }
    return [
        'ok' => $ok,
        'printer' => $printer,
        'status' => $ok ? 'conectada' : 'no_disponible',
        'detail' => implode(' · ', $detalle),
        'jobs' => $jobs,
    ];
}

/**
 * Normaliza serie: sin comillas, máx 14 (últimos).
 */
function etiquetas_normalizar_serie(string $texto): string
{
    $t = trim($texto);
    $t = str_replace(['"', "'"], '', $t);
    if ($t === '') {
        return 'TEST';
    }
    if (strlen($t) > 14) {
        $t = substr($t, -14);
    }
    return $t;
}

/**
 * Code 128 (EPL): título arriba + barras + serie debajo.
 */
function etiquetas_build_epl(string $texto): string
{
    $t = etiquetas_normalizar_serie($texto);

    $lines = [
        'N',
        'q406',
        'Q203,26',
        'A20,8,0,2,1,1,N,"Serie Nro:"',
        'A20,28,0,2,1,1,N,"Barrios Computacion"',
        'B30,52,0,1,2,3,55,N,"' . $t . '"',
        'A30,120,0,3,1,1,N,"' . $t . '"',
        'P1',
        '',
    ];
    return implode("\r\n", $lines);
}

/**
 * QR (ZPL): texto a la izquierda, QR grande a la derecha.
 * La GC420d suele aceptar ZPL en RAW aunque el driver diga EPL.
 */
function etiquetas_build_zpl_qr(string $texto): string
{
    $t = etiquetas_normalizar_serie($texto);
    // Escapar ^ y ~ en ZPL
    $t = str_replace(['^', '~'], '', $t);

    // Magnificación QR ~4–5 para que se lea bien en etiqueta ~50mm
    return "^XA\r\n"
        . "^PW406\r\n"
        . "^LL203\r\n"
        . "^CF0,22\r\n"
        . "^FO18,18^FDSerie Nro:^FS\r\n"
        . "^FO18,46^FDBarrios Computacion^FS\r\n"
        . "^CF0,30\r\n"
        . "^FO18,95^FD{$t}^FS\r\n"
        . "^FO230,22^BQN,2,5^FDQA,{$t}^FS\r\n"
        . "^XZ\r\n";
}

/**
 * @param 'barcode'|'qr' $modo
 */
function etiquetas_build_payload(string $texto, string $modo = 'barcode'): string
{
    if ($modo === 'qr') {
        return etiquetas_build_zpl_qr($texto);
    }
    return etiquetas_build_epl($texto);
}

/**
 * Envía bytes raw a la cola de Windows.
 * @return array{ok:bool, error?:string, printer?:string}
 */
function etiquetas_print_raw(string $payload, ?string $printer = null): array
{
    $printer = $printer ?: etiquetas_printer_name();
    $tmp = tempnam(sys_get_temp_dir(), 'zpl');
    if ($tmp === false) {
        return ['ok' => false, 'error' => 'No se pudo crear archivo temporal.'];
    }
    $prn = $tmp . '.prn';
    @unlink($tmp);
    if (file_put_contents($prn, $payload) === false) {
        return ['ok' => false, 'error' => 'No se pudo escribir el archivo de impresión.'];
    }

    // PowerShell: copia binaria a la impresora local (USB / cola Win)
    $ps = <<<'PS'
param([string]$File, [string]$Printer)
$ErrorActionPreference = 'Stop'
Add-Type -TypeDefinition @"
using System;
using System.IO;
using System.Runtime.InteropServices;
public class RawPrint {
  [StructLayout(LayoutKind.Sequential, CharSet=CharSet.Ansi)]
  public class DOCINFOA {
    [MarshalAs(UnmanagedType.LPStr)] public string pDocName;
    [MarshalAs(UnmanagedType.LPStr)] public string pOutputFile;
    [MarshalAs(UnmanagedType.LPStr)] public string pDataType;
  }
  [DllImport("winspool.Drv", EntryPoint="OpenPrinterA", SetLastError=true, CharSet=CharSet.Ansi)]
  public static extern bool OpenPrinter(string szPrinter, out IntPtr hPrinter, IntPtr pd);
  [DllImport("winspool.Drv", EntryPoint="ClosePrinter", SetLastError=true)]
  public static extern bool ClosePrinter(IntPtr hPrinter);
  [DllImport("winspool.Drv", EntryPoint="StartDocPrinterA", SetLastError=true, CharSet=CharSet.Ansi)]
  public static extern bool StartDocPrinter(IntPtr hPrinter, int level, [In] DOCINFOA di);
  [DllImport("winspool.Drv", EntryPoint="EndDocPrinter", SetLastError=true)]
  public static extern bool EndDocPrinter(IntPtr hPrinter);
  [DllImport("winspool.Drv", EntryPoint="StartPagePrinter", SetLastError=true)]
  public static extern bool StartPagePrinter(IntPtr hPrinter);
  [DllImport("winspool.Drv", EntryPoint="EndPagePrinter", SetLastError=true)]
  public static extern bool EndPagePrinter(IntPtr hPrinter);
  [DllImport("winspool.Drv", EntryPoint="WritePrinter", SetLastError=true)]
  public static extern bool WritePrinter(IntPtr hPrinter, IntPtr pBytes, int dwCount, out int dwWritten);
  public static bool Send(string printer, string path) {
    IntPtr h; if (!OpenPrinter(printer, out h, IntPtr.Zero)) return false;
    var di = new DOCINFOA(); di.pDocName = "EtiquetaSerie"; di.pDataType = "RAW";
    if (!StartDocPrinter(h, 1, di)) { ClosePrinter(h); return false; }
    StartPagePrinter(h);
    byte[] bytes = File.ReadAllBytes(path);
    IntPtr p = Marshal.AllocHGlobal(bytes.Length);
    Marshal.Copy(bytes, 0, p, bytes.Length);
    int written; bool ok = WritePrinter(h, p, bytes.Length, out written);
    Marshal.FreeHGlobal(p);
    EndPagePrinter(h); EndDocPrinter(h); ClosePrinter(h);
    return ok;
  }
}
"@
if (-not [RawPrint]::Send($Printer, $File)) { throw "WritePrinter falló (impresora='$Printer')." }
PS;

    $psFile = $prn . '.ps1';
    file_put_contents($psFile, $ps);

    $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -File '
        . escapeshellarg($psFile)
        . ' -File ' . escapeshellarg($prn)
        . ' -Printer ' . escapeshellarg($printer);

    $out = [];
    $code = 0;
    exec($cmd . ' 2>&1', $out, $code);
    @unlink($prn);
    @unlink($psFile);

    if ($code !== 0) {
        return [
            'ok' => false,
            'printer' => $printer,
            'error' => trim(implode("\n", $out)) ?: ('Error al imprimir (código ' . $code . ').'),
        ];
    }
    return ['ok' => true, 'printer' => $printer];
}
