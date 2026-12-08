# Lists the layout of ComSec's database (D-032): every table with its row count, columns and
# keys, and the links between tables. Names and counts only: no client data is read.
# Uses the read-only login from .env (COMSEC_DB_*). Run on the AI PC:
#   powershell -ExecutionPolicy Bypass -File C:\OfficeAI\office-ai-assistant\backend\resources\scripts\comsec-schema.ps1
# Writes comsec-schema.txt into the Dropbox folder (for the developer, to map the tables).
param([string]$Out = (Join-Path $env:USERPROFILE 'Dropbox\comsec-schema.txt'))
$ErrorActionPreference = 'Stop'

$data = if ($env:OFFICEAI_DATA) { $env:OFFICEAI_DATA } else { 'C:\OfficeAI\data' }
$envFile = Join-Path $data '.env'
if (-not (Test-Path $envFile)) { Write-Host "No .env at $envFile" -ForegroundColor Red; exit 1 }
$cfg = @{}
foreach ($line in Get-Content $envFile) {
    if ($line -match '^\s*(COMSEC_DB_[A-Z]+)\s*=\s*(.*)$') {
        $value = $Matches[2].Trim()
        if ($value.Length -ge 2 -and (($value.StartsWith('"') -and $value.EndsWith('"')) -or ($value.StartsWith("'") -and $value.EndsWith("'")))) { $value = $value.Substring(1, $value.Length - 2) }
        $cfg[$Matches[1]] = $value
    }
}
foreach ($k in 'COMSEC_DB_SERVER', 'COMSEC_DB_DATABASE', 'COMSEC_DB_USERNAME', 'COMSEC_DB_PASSWORD') {
    if (-not $cfg[$k]) { Write-Host "$k is missing in $envFile" -ForegroundColor Red; exit 1 }
}

$b = New-Object System.Data.SqlClient.SqlConnectionStringBuilder
$b['Data Source'] = $cfg.COMSEC_DB_SERVER
$b['Initial Catalog'] = $cfg.COMSEC_DB_DATABASE
$b['User ID'] = $cfg.COMSEC_DB_USERNAME
$b['Password'] = $cfg.COMSEC_DB_PASSWORD
$b['Connect Timeout'] = 15
$c = New-Object System.Data.SqlClient.SqlConnection $b.ConnectionString
$c.Open()

function Query([string]$sql) {
    $q = $c.CreateCommand(); $q.CommandText = $sql; $q.CommandTimeout = 120
    $t = New-Object System.Data.DataTable; $t.Load($q.ExecuteReader()); return ,$t
}

$tables = Query @"
SELECT s.name AS sch, t.name AS tbl, SUM(p.rows) AS row_count
FROM sys.tables t JOIN sys.schemas s ON s.schema_id = t.schema_id
JOIN sys.partitions p ON p.object_id = t.object_id AND p.index_id IN (0, 1)
GROUP BY s.name, t.name ORDER BY s.name, t.name
"@
$columns = Query @"
SELECT TABLE_SCHEMA AS sch, TABLE_NAME AS tbl, COLUMN_NAME AS col, DATA_TYPE AS type,
       CHARACTER_MAXIMUM_LENGTH AS len, IS_NULLABLE AS nullable
FROM INFORMATION_SCHEMA.COLUMNS ORDER BY TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION
"@
$keys = Query @"
SELECT s.name AS sch, t.name AS tbl, c.name AS col
FROM sys.indexes i JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
JOIN sys.tables t ON t.object_id = i.object_id JOIN sys.schemas s ON s.schema_id = t.schema_id
WHERE i.is_primary_key = 1 ORDER BY s.name, t.name, ic.key_ordinal
"@
$links = Query @"
SELECT OBJECT_NAME(f.parent_object_id) AS from_tbl, COL_NAME(fc.parent_object_id, fc.parent_column_id) AS from_col,
       OBJECT_NAME(f.referenced_object_id) AS to_tbl, COL_NAME(fc.referenced_object_id, fc.referenced_column_id) AS to_col
FROM sys.foreign_keys f JOIN sys.foreign_key_columns fc ON fc.constraint_object_id = f.object_id
ORDER BY from_tbl, from_col
"@
$views = Query "SELECT s.name AS sch, v.name AS vw FROM sys.views v JOIN sys.schemas s ON s.schema_id = v.schema_id ORDER BY s.name, v.name"
$c.Close()

$lines = New-Object System.Collections.Generic.List[string]
$lines.Add("ComSec database layout: $($cfg.COMSEC_DB_DATABASE) on $($cfg.COMSEC_DB_SERVER), $(Get-Date -Format 'yyyy-MM-dd HH:mm')")
$lines.Add("$($tables.Rows.Count) tables, $($views.Rows.Count) views, $($links.Rows.Count) links. Names and counts only.")
$lines.Add('')
$pk = @{}
foreach ($k in $keys.Rows) { $pk["$($k.sch).$($k.tbl).$($k.col)"] = $true }
$byTable = $columns.Rows | Group-Object { "$($_.sch).$($_.tbl)" } -AsHashTable -AsString
foreach ($t in $tables.Rows) {
    $name = "$($t.sch).$($t.tbl)"
    $lines.Add("## $name  ($($t.row_count) rows)")
    foreach ($col in $byTable[$name]) {
        $type = if ($col.len -is [DBNull]) { $col.type } elseif ($col.len -eq -1) { "$($col.type)(max)" } else { "$($col.type)($($col.len))" }
        $flags = @()
        if ($pk["$name.$($col.col)"]) { $flags += 'PK' }
        if ($col.nullable -eq 'NO') { $flags += 'not null' }
        $lines.Add("  $($col.col)  $type$(if ($flags) { '  [' + ($flags -join ', ') + ']' })")
    }
    $lines.Add('')
}
$lines.Add('# Links (foreign keys)')
foreach ($l in $links.Rows) { $lines.Add("  $($l.from_tbl).$($l.from_col) -> $($l.to_tbl).$($l.to_col)") }
$lines.Add('')
$lines.Add('# Views')
foreach ($v in $views.Rows) { $lines.Add("  $($v.sch).$($v.vw)") }
$lines | Set-Content -Path $Out -Encoding UTF8
Write-Host "Done: $($tables.Rows.Count) tables written to $Out" -ForegroundColor Green
