# Blocks the assistant's read-only login from the columns where ComSec keeps passwords
# (D-032), so they can never be read, even by mistake. Uses the AI PC account's administrator
# rights on the server; asks for nothing. Safe to run again. Run on the AI PC:
#   powershell -ExecutionPolicy Bypass -File C:\OfficeAI\office-ai-assistant\backend\resources\scripts\protect-comsec-secrets.ps1
param(
    [string]$Server = '192.168.1.10\SPC',
    [string]$Database = 'Secretary',
    [string]$Login = 'officeai_reader'
)
$ErrorActionPreference = 'Stop'

# Found in the database layout (comsec-schema.txt).
$secrets = @(
    'dbo.Company.Password',
    'dbo.Personal.MyCoIDPassword',
    'dbo.Personal.EbosPassword',
    'dbo.EmailSetting.LogonPassword',
    'dbo.SuperiorTaxCompServerName.SQLPassword',
    'dbo.[User].Password'
)

$c = New-Object System.Data.SqlClient.SqlConnection "Server=$Server;Database=$Database;Integrated Security=True;Connect Timeout=15"
$c.Open()
$cmd = $c.CreateCommand()
foreach ($s in $secrets) {
    $i = $s.LastIndexOf('.')
    $table = $s.Substring(0, $i)
    $column = $s.Substring($i + 1)
    $cmd.CommandText = "DENY SELECT ON $table ([$column]) TO [$Login];"
    [void]$cmd.ExecuteNonQuery()
    Write-Host "Blocked: $s"
}
# Check as the server sees it: the login has no SELECT on any of these columns.
$cmd.CommandText = "EXECUTE AS LOGIN = '$Login'; SELECT " + (($secrets | ForEach-Object {
    $i = $_.LastIndexOf('.'); "HAS_PERMS_BY_NAME('$($_.Substring(0, $i))', 'OBJECT', 'SELECT', '$($_.Substring($i + 1))', 'COLUMN')"
}) -join ' + ') + " AS readable; REVERT;"
$readable = [int]$cmd.ExecuteScalar()
$c.Close()
if ($readable -eq 0) {
    Write-Host "Done: '$Login' cannot read any of these $($secrets.Count) password columns." -ForegroundColor Green
} else {
    Write-Host "Check failed: $readable of the columns are still readable. Send this to the developer." -ForegroundColor Red
    exit 1
}
