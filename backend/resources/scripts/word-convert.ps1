# Converts Word files with Microsoft Word, in one Word session (D-030): .doc -> .docx for
# forms sent as .doc, and filled forms -> PDF. Run by App\Forms\WordConverter.
#   -List  a JSON file: [{"from": "C:\\...\\a.doc", "to": "C:\\...\\a.docx"}, ...]
#   -To    docx | pdf
# Prints one line per file: "ok <to>" or "failed <from>: <reason>".
param([Parameter(Mandatory)] [string]$List, [Parameter(Mandatory)] [ValidateSet('docx', 'pdf')] [string]$To)

$ErrorActionPreference = 'Stop'
$items = Get-Content -Raw -LiteralPath $List | ConvertFrom-Json
$word = New-Object -ComObject Word.Application
try {
    $word.Visible = $false
    $word.DisplayAlerts = 0                 # wdAlertsNone
    $word.AutomationSecurity = 3            # msoAutomationSecurityForceDisable: no macros
    foreach ($item in $items) {
        $doc = $null
        try {
            # FileName, ConfirmConversions, ReadOnly, AddToRecentFiles
            $doc = $word.Documents.Open([string]$item.from, $false, $true, $false)
            if ($To -eq 'pdf') {
                $doc.ExportAsFixedFormat([string]$item.to, 17)   # wdExportFormatPDF
            } else {
                $doc.SaveAs2([string]$item.to, 16)               # wdFormatDocumentDefault (.docx)
            }
            "ok $($item.to)"
        } catch {
            "failed $($item.from): $($_.Exception.Message)"
        } finally {
            if ($doc) { $doc.Close([ref]0) }                     # wdDoNotSaveChanges
        }
    }
} finally {
    $word.Quit([ref]0)
    [System.Runtime.InteropServices.Marshal]::ReleaseComObject($word) | Out-Null
}
