$ErrorActionPreference = 'Stop'
$backend = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\backend')).Path
$artisan = Join-Path $backend 'artisan'
$php = (Get-Command php-win.exe -CommandType Application).Source
$name = 'AgniShop Mobile Variant Queue'
if (!(Test-Path -LiteralPath $artisan -PathType Leaf)) { throw 'Laravel artisan tidak ditemukan.' }

# Run only jobs submitted via the queue API, never old manual drafts.
$action = New-ScheduledTaskAction -Execute $php -Argument ('"{0}" mobile-variants:process-queue' -f $artisan) -WorkingDirectory $backend
$timer = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Hours 4)
$existing = Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
if ($existing -and ($existing.Actions.Count -ne 1 -or $existing.Actions[0].Arguments -ne $action.Arguments)) {
    throw 'Nama tugas sudah digunakan program lain.'
}
Register-ScheduledTask -TaskName $name -Action $action -Trigger $timer -Settings $settings `
    -Description 'Proses antrean tambah dan edit varian dari Kelola Produk.' -Force |
    Select-Object TaskName, State
