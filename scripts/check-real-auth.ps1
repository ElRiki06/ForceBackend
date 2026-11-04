param([ValidateSet('Admin','NonAdmin')][string]$Account = 'Admin', [switch]$DemoOrder, [switch]$WaitForExpiry)
$ErrorActionPreference = 'Stop'
if ($DemoOrder -and $Account -ne 'Admin') { throw 'DemoOrder requires the authorized administrator account.' }
Add-Type -AssemblyName System.Net.Http
$handler = [System.Net.Http.HttpClientHandler]::new()
$handler.AllowAutoRedirect = $false
$handler.UseProxy = $false
$client = [System.Net.Http.HttpClient]::new($handler)
$client.Timeout = [TimeSpan]::FromSeconds(15)
$key = $email = $password = $token = $session = $null
$exitCode = 1

function Read-PrivateValue([string]$label) {
    $secure = Read-Host $label -AsSecureString
    $pointer = [IntPtr]::Zero
    try {
        $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
        return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    } finally {
        if ($pointer -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
        $secure.Dispose()
    }
}

try {
    # Prompt values never enter shell history, command arguments or persistent files.
    $key = Read-PrivateValue 'Existing Supabase publishable key (hidden)'
    $email = Read-PrivateValue "$Account account email (hidden)"
    $password = Read-PrivateValue "$Account account password (hidden)"
    $request = [System.Net.Http.HttpRequestMessage]::new([System.Net.Http.HttpMethod]::Post, 'https://nnhfynhgyikaimconqwr.supabase.co/auth/v1/token?grant_type=password')
    $response = $null
    try {
        $request.Headers.Add('apikey', $key)
        $request.Content = [System.Net.Http.StringContent]::new((@{ email=$email; password=$password } | ConvertTo-Json -Compress), [Text.Encoding]::UTF8, 'application/json')
        $response = $client.SendAsync($request).GetAwaiter().GetResult()
        if (-not $response.IsSuccessStatusCode) {
            Write-Output "Supabase Auth login rejected: HTTP $([int]$response.StatusCode). Details suppressed."
            # Only recognized machine codes may leave this process; never print the body/message.
            $failure = $null
            try { $failure = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json } catch { }
            $code = if ($failure.error_code) { [string]$failure.error_code } else { [string]$failure.code }
            $guidance = switch ($code) {
                'invalid_credentials' { 'Email/password rejected. Use an existing Authentication > Users account, not Dashboard or database credentials.' }
                'email_not_confirmed' { 'The Auth account email is not confirmed. Complete its normal email confirmation flow.' }
                'email_provider_disabled' { 'Email/password sign-in is disabled in this project. Use the existing sign-in flow; do not change providers automatically.' }
                'user_banned' { 'This Auth account is banned. Ask the project owner to review it.' }
                'over_request_rate_limit' { 'Auth rate limit reached. Stop retrying and wait before another attempt.' }
                'over_email_send_rate_limit' { 'Email rate limit reached. Stop retrying.' }
                'validation_failed' { 'Auth rejected the input format. Enter only the requested values, without quotes or variable names.' }
                default { $null }
            }
            if ($guidance) { Write-Output "Auth code: $code. $guidance" }
            else { Write-Output 'Unclassified Auth rejection; response body remains hidden.' }
            throw 'Login failed'
        }
        $session = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
        $token = $session.access_token
        if ([string]::IsNullOrWhiteSpace($token)) { throw 'No access token' }
        Write-Output 'Supabase Auth login: HTTP 200; authentic access token retained only in process memory.'
    } finally {
        $request.Dispose()
        if ($response) { $response.Dispose() }
        $password = $null
    }
    $paths = if ($Account -eq 'Admin') { @('/api/v1/admin/me','/api/v1/admin/dashboard','/api/v1/admin/orders') } else { @('/api/v1/admin/me','/api/v1/admin/orders') }
    $expected = if ($Account -eq 'Admin') { 200 } else { 403 }
    $allPassed = $true
    foreach ($path in $paths) {
        $request = [System.Net.Http.HttpRequestMessage]::new([System.Net.Http.HttpMethod]::Get, ('http://127.0.0.1:18080'+$path))
        $response = $null
        try {
            $request.Headers.Accept.ParseAdd('application/json')
            $request.Headers.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $token)
            $response = $client.SendAsync($request).GetAwaiter().GetResult()
            $body = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
            $shape = if ($expected -eq 200) { $null -ne $body.data } else { $null -ne $body.error.code }
            $passed = [int]$response.StatusCode -eq $expected -and $shape -and $response.Content.Headers.ContentType.MediaType -eq 'application/json'
            $allPassed = $allPassed -and $passed
            [pscustomobject]@{ path=$path; expected=$expected; observed=[int]$response.StatusCode; passed=$passed } | ConvertTo-Json -Compress
        } finally {
            $request.Dispose()
            if ($response) { $response.Dispose() }
        }
    }
    if ($allPassed -and $DemoOrder) {
        # Explicitly authorized F-03 creation/replays only. Token stays off argv and disk.
        $token | & (Join-Path $PSScriptRoot 'php.ps1') -PhpArguments @((Join-Path $PSScriptRoot 'check-demo-order.php'))
        $allPassed = $LASTEXITCODE -eq 0
    }
    if ($allPassed -and $WaitForExpiry) {
        # The token came from a successful real Auth login above, never a fabricated JWT.
        $expiresAt = [long]$session.expires_at
        if (-not $expiresAt) { $expiresAt = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds() + [long]$session.expires_in }
        $remaining = $expiresAt + 2 - [DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
        if ($remaining -lt 0 -or $remaining -gt 86400) { throw 'Unexpected expiry; no token persisted.' }
        Write-Output 'Waiting for this authentic access token to expire. Keep this terminal open; token is held only in memory.'
        while ([DateTimeOffset]::UtcNow.ToUnixTimeSeconds() -le $expiresAt + 1) { Start-Sleep -Seconds 5 }
        $request = [System.Net.Http.HttpRequestMessage]::new([System.Net.Http.HttpMethod]::Get, 'http://127.0.0.1:18080/api/v1/admin/me')
        $response = $null
        try {
            $request.Headers.Accept.ParseAdd('application/json')
            $request.Headers.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $token)
            $response = $client.SendAsync($request).GetAwaiter().GetResult()
            $body = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
            $allPassed = [int]$response.StatusCode -eq 401 -and $null -ne $body.error.code
            $evidence = [ordered]@{ test='authentic-expired-token'; expected=401; observed=[int]$response.StatusCode; passed=$allPassed; expired_at=$expiresAt; checked_at=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds() }
            $evidence | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $PSScriptRoot '../docs/F03_EXPIRY_EVIDENCE.json') -Encoding UTF8
            $evidence | ConvertTo-Json -Compress
        } finally {
            $request.Dispose()
            if ($response) { $response.Dispose() }
        }
    }
    if ($allPassed) { $exitCode = 0 }
} catch {
    Write-Output 'Verification incomplete; credentials, tokens and exception details suppressed.'
} finally {
    $session = $token = $password = $email = $key = $null
    $client.Dispose()
    $handler.Dispose()
}
exit $exitCode
