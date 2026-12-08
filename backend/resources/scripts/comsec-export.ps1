# Exports every table of ComSec's database (D-032) for the backend's copy of it
# (App\Comsec\ComsecMirror): one JSON file per table, plus manifest.json. Read-only login only;
# the columns it may not read (ComSec's passwords) and stored files (binary columns) are left out.
# Called by the backend with the login in environment variables (never on the command line):
#   COMSEC_DB_SERVER, COMSEC_DB_DATABASE, COMSEC_DB_USERNAME, COMSEC_DB_PASSWORD
param([Parameter(Mandatory)] [string]$OutDir)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Web.Extensions

foreach ($k in 'COMSEC_DB_SERVER', 'COMSEC_DB_DATABASE', 'COMSEC_DB_USERNAME', 'COMSEC_DB_PASSWORD') {
    if (-not [Environment]::GetEnvironmentVariable($k)) { [Console]::Error.WriteLine("$k is not set"); exit 2 }
}
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$b = New-Object System.Data.SqlClient.SqlConnectionStringBuilder
$b['Data Source'] = $env:COMSEC_DB_SERVER
$b['Initial Catalog'] = $env:COMSEC_DB_DATABASE
$b['User ID'] = $env:COMSEC_DB_USERNAME
$b['Password'] = $env:COMSEC_DB_PASSWORD
$b['Connect Timeout'] = 15
$c = New-Object System.Data.SqlClient.SqlConnection $b.ConnectionString
$c.Open()

function Query([string]$sql) {
    $q = $c.CreateCommand(); $q.CommandText = $sql; $q.CommandTimeout = 300
    $t = New-Object System.Data.DataTable; $t.Load($q.ExecuteReader()); return ,$t
}

# Every column the login may read, except stored files.
$columns = Query @"
SELECT s.name AS sch, t.name AS tbl, c.name AS col, ty.name AS type, c.column_id AS pos,
       CASE WHEN EXISTS (SELECT 1 FROM sys.index_columns ic JOIN sys.indexes i ON i.object_id = ic.object_id AND i.index_id = ic.index_id
                         WHERE i.is_primary_key = 1 AND ic.object_id = c.object_id AND ic.column_id = c.column_id) THEN 1 ELSE 0 END AS pk
FROM sys.tables t JOIN sys.schemas s ON s.schema_id = t.schema_id
JOIN sys.columns c ON c.object_id = t.object_id JOIN sys.types ty ON ty.user_type_id = c.user_type_id
WHERE ty.name NOT IN ('image', 'varbinary', 'binary', 'timestamp', 'rowversion')
  AND HAS_PERMS_BY_NAME(QUOTENAME(s.name) + '.' + QUOTENAME(t.name), 'OBJECT', 'SELECT', c.name, 'COLUMN') = 1
ORDER BY s.name, t.name, c.column_id
"@

# Reading every value one by one in PowerShell took over 4 minutes for ComSec's ~175,000 rows;
# this small C# reader, compiled by Windows' own .NET, does the same in seconds.
$fast = $true
try {
    Add-Type -ReferencedAssemblies 'System.Data' -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.Data.SqlClient;
using System.Globalization;

public static class ComsecRows
{
    public static List<object[]> Read(SqlConnection connection, string sql)
    {
        var rows = new List<object[]>();
        using (var command = connection.CreateCommand())
        {
            command.CommandText = sql;
            command.CommandTimeout = 300;
            using (var reader = command.ExecuteReader())
            {
                int n = reader.FieldCount;
                while (reader.Read())
                {
                    var row = new object[n];
                    reader.GetValues(row);
                    for (int i = 0; i < n; i++)
                    {
                        object v = row[i];
                        if (v is DBNull || v is byte[]) row[i] = null;
                        else if (v is DateTime) row[i] = ((DateTime)v).ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture);
                        else if (v is decimal) row[i] = ((decimal)v).ToString(CultureInfo.InvariantCulture);
                        else if (v is Guid || v is TimeSpan || v is DateTimeOffset) row[i] = Convert.ToString(v, CultureInfo.InvariantCulture);
                    }
                    rows.Add(row);
                }
            }
        }
        return rows;
    }
}
'@
} catch {
    $fast = $false
    [Console]::Error.WriteLine("Fast reader not available, reading slowly: $($_.Exception.Message)")
}

# The same in plain PowerShell, if the C# reader could not be compiled.
function SlowRows([string]$sql) {
    $q = $c.CreateCommand(); $q.CommandText = $sql; $q.CommandTimeout = 300
    $r = $q.ExecuteReader()
    $list = New-Object System.Collections.Generic.List[object]
    while ($r.Read()) {
        $row = New-Object object[] $r.FieldCount
        for ($i = 0; $i -lt $r.FieldCount; $i++) {
            $v = $r.GetValue($i)
            $row[$i] = if ($v -is [DBNull] -or $v -is [byte[]]) { $null }
                elseif ($v -is [DateTime]) { $v.ToString('yyyy-MM-dd HH:mm:ss', [Globalization.CultureInfo]::InvariantCulture) }
                elseif ($v -is [decimal]) { $v.ToString([Globalization.CultureInfo]::InvariantCulture) }
                elseif ($v -is [Guid]) { $v.ToString() }
                else { $v }
        }
        $list.Add($row)
    }
    $r.Close()
    return ,$list
}

# A table whose read is cut off (the network dropped, "semaphore timeout") is read
# again on a fresh connection, up to four times, waiting a little longer each time.
function ReadTable([string]$sql) {
    for ($attempt = 1; ; $attempt++) {
        try {
            if ($c.State -ne 'Open') { $c.Open() }
            if ($fast) { $read = [ComsecRows]::Read($c, $sql) } else { $read = SlowRows $sql }
            return ,$read
        } catch {
            if ($attempt -ge 4) { throw }
            [Console]::Error.WriteLine("Reading again (attempt $($attempt + 1)) after: $($_.Exception.Message)")
            try { $c.Close() } catch { }
            [System.Data.SqlClient.SqlConnection]::ClearPool($c)
            Start-Sleep -Seconds (5 * $attempt)
        }
    }
}

$json = New-Object System.Web.Script.Serialization.JavaScriptSerializer
$json.MaxJsonLength = [int]::MaxValue
$utf8 = New-Object System.Text.UTF8Encoding($false)
$manifest = New-Object System.Collections.Generic.List[object]
$started = Get-Date

foreach ($group in ($columns.Rows | Group-Object { "$($_.sch)|$($_.tbl)" })) {
    $sch, $tbl = $group.Name.Split('|', 2)
    $cols = @($group.Group | Sort-Object pos)
    $names = @($cols | ForEach-Object { [string]$_.col })
    $select = "SELECT " + (($names | ForEach-Object { '[' + $_.Replace(']', ']]') + ']' }) -join ', ') + " FROM [$($sch.Replace(']', ']]'))].[$($tbl.Replace(']', ']]'))]"
    $rows = ReadTable $select
    $file = "$sch.$tbl.json"
    $body = @{ schema = $sch; table = $tbl; columns = $names; types = @($cols | ForEach-Object { [string]$_.type });
               keys = @($cols | Where-Object { $_.pk -eq 1 } | ForEach-Object { [string]$_.col }); rows = $rows.ToArray() }
    [IO.File]::WriteAllText((Join-Path $OutDir $file), $json.Serialize($body), $utf8)
    $manifest.Add(@{ schema = $sch; table = $tbl; file = $file; rows = $rows.Count; columns = $names.Count })
}
$c.Close()

$summary = @{ server = $env:COMSEC_DB_SERVER; database = $env:COMSEC_DB_DATABASE; started = $started.ToString('yyyy-MM-dd HH:mm:ss');
              finished = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss'); tables = $manifest.ToArray() }
[IO.File]::WriteAllText((Join-Path $OutDir 'manifest.json'), $json.Serialize($summary), $utf8)
Write-Output "ok $($manifest.Count) tables"
