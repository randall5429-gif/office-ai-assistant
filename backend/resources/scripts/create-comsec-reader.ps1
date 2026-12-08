# Creates the read-only SQL login the assistant uses to read ComSec's database (D-032,
# COMSEC_DATABASE.md), with the AI PC account's administrator rights on the server, then
# logs in as it and shows that it can read but not change anything. Run once on the AI PC:
#   powershell -ExecutionPolicy Bypass -File C:\OfficeAI\office-ai-assistant\backend\resources\scripts\create-comsec-reader.ps1
# The password is asked for twice, not shown, and not stored anywhere by this script.
param(
    [string]$Server = '192.168.1.10\SPC',
    [string]$Database = 'Secretary',
    [string]$Login = 'officeai_reader'
)
$ErrorActionPreference = 'Stop'

function Plain([Security.SecureString]$s) {
    $b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s)
    try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($b) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }
}

Write-Host "This creates the login '$Login' on $Server that can only READ the $Database database."
Write-Host 'Type a new password for it (at least 12 characters; letters, digits and a symbol). It is not shown.'
$one = Plain (Read-Host 'New password' -AsSecureString)
$two = Plain (Read-Host 'Same password again' -AsSecureString)
if ($one -ne $two) { Write-Host 'The two passwords differ. Nothing was changed; run it again.' -ForegroundColor Red; exit 1 }
if ($one.Length -lt 12) { Write-Host 'The password is shorter than 12 characters. Nothing was changed; run it again.' -ForegroundColor Red; exit 1 }

$quoted = $one.Replace("'", "''")
try {
    $admin = New-Object System.Data.SqlClient.SqlConnection "Server=$Server;Integrated Security=True;Connect Timeout=15"
    $admin.Open()
    $cmd = $admin.CreateCommand()
    $cmd.CommandText = "IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name = '$Login') CREATE LOGIN [$Login] WITH PASSWORD = '$quoted', CHECK_POLICY = ON, DEFAULT_DATABASE = [$Database]; ELSE ALTER LOGIN [$Login] WITH PASSWORD = '$quoted';"
    [void]$cmd.ExecuteNonQuery()
    $cmd.CommandText = "USE [$Database]; IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = '$Login') CREATE USER [$Login] FOR LOGIN [$Login]; EXEC sp_addrolemember 'db_datareader', '$Login'; DENY INSERT, UPDATE, DELETE, EXECUTE, ALTER ON DATABASE::[$Database] TO [$Login];"
    [void]$cmd.ExecuteNonQuery()
    $admin.Close()
} catch {
    Write-Host "Could not create the login: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}

try {
    $test = New-Object System.Data.SqlClient.SqlConnection "Server=$Server;Database=$Database;User ID=$Login;Password=$one;Connect Timeout=15"
    $test.Open()
    $q = $test.CreateCommand()
    $q.CommandText = "SELECT SUSER_NAME() AS login, (SELECT COUNT(*) FROM sys.tables) AS tables_readable, IS_SRVROLEMEMBER('sysadmin') AS is_admin, HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'INSERT') AS can_insert, HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'UPDATE') AS can_update, HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'DELETE') AS can_delete"
    $t = New-Object System.Data.DataTable
    $t.Load($q.ExecuteReader())
    $test.Close()
    $t | Format-Table -AutoSize | Out-String | Write-Host
    $row = $t.Rows[0]
    if ($row.tables_readable -gt 0 -and $row.is_admin -eq 0 -and $row.can_insert -eq 0 -and $row.can_update -eq 0 -and $row.can_delete -eq 0) {
        Write-Host "Done: '$Login' can read ComSec's tables and cannot change anything." -ForegroundColor Green
        Write-Host 'Now put these lines in C:\OfficeAI\data\.env (with the password you just typed):'
        Write-Host "  COMSEC_DB_SERVER=$Server"
        Write-Host "  COMSEC_DB_DATABASE=$Database"
        Write-Host "  COMSEC_DB_USERNAME=$Login"
        Write-Host '  COMSEC_DB_PASSWORD=<the password>'
    } else {
        Write-Host 'The login was made but the check above is not as expected: send the table to the developer.' -ForegroundColor Yellow
    }
} catch {
    Write-Host "The login was made but could not log in: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
} finally {
    $one = $null; $two = $null; $quoted = $null
}
