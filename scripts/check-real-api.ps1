param([switch]$RealTokens)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Net.Http
$handler = [System.Net.Http.HttpClientHandler]::new()
$handler.AllowAutoRedirect = $false
$handler.UseProxy = $false
$client = [System.Net.Http.HttpClient]::new($handler)
$client.BaseAddress = [Uri]'http://127.0.0.1:18080'
$client.Timeout = [TimeSpan]::FromSeconds(15)
$failed = 0

function Test-ApiResponse([string]$label, [string]$method, [string]$path, [int]$expected, [string]$token = '') {
    $request = [System.Net.Http.HttpRequestMessage]::new([System.Net.Http.HttpMethod]::new($method), $path)
    $request.Headers.Accept.ParseAdd('application/json')
    if ($token) { $request.Headers.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $token) }
    if ($method -eq 'POST') { $request.Content = [System.Net.Http.StringContent]::new('{}', [Text.Encoding]::UTF8, 'application/json') }
    $response = $null
    try {
        $response = $client.SendAsync($request).GetAwaiter().GetResult()
        $body = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
        $status = [int]$response.StatusCode
        $json = $response.Content.Headers.ContentType.MediaType -eq 'application/json'
        $shape = if ($expected -ge 400) { $null -ne $body.error.code -and $null -ne $body.error.message } else { $null -ne $body.data }
        $passed = $status -eq $expected -and $json -and $shape
        if (-not $passed) { $script:failed++ }
        [pscustomobject]@{ test=$label; expected=$expected; observed=$status; json=$json; shape=$shape; passed=$passed } | ConvertTo-Json -Compress
    } catch {
        $script:failed++
        Write-Output "$label failed; exception details suppressed."
    } finally {
        if ($response) { $response.Dispose() }
        $request.Dispose()
    }
}

function Test-PrivateToken([string]$label, [int]$expected, [switch]$AdministrativeReads) {
    $secure = Read-Host "$label access token (hidden; never paste into chat)" -AsSecureString
    $pointer = [IntPtr]::Zero
    $token = $null
    try {
        $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
        $token = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
        if ([string]::IsNullOrWhiteSpace($token)) { throw 'Token required' }
        Test-ApiResponse $label GET '/api/v1/admin/me' $expected $token
        if ($AdministrativeReads) {
            Test-ApiResponse 'admin-dashboard' GET '/api/v1/admin/dashboard' 200 $token
            Test-ApiResponse 'admin-orders' GET '/api/v1/admin/orders' 200 $token
        }
    } finally {
        $token = $null
        if ($pointer -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
        $secure.Dispose()
    }
}

try {
    Test-ApiResponse 'health' GET '/api/v1/health' 200
    Test-ApiResponse 'missing-token-me' GET '/api/v1/admin/me' 401
    Test-ApiResponse 'missing-token-orders' GET '/api/v1/admin/orders' 401
    Test-ApiResponse 'missing-token-create' POST '/api/v1/demo-orders' 401
    Test-ApiResponse 'invented-token' GET '/api/v1/admin/me' 401 'invalid-integration-token'
    if ($RealTokens) {
        Test-PrivateToken 'authentic-admin' 200 -AdministrativeReads
        Test-PrivateToken 'authentic-non-admin' 403
        Test-PrivateToken 'authentic-expired' 401
    }
} finally {
    $client.Dispose()
    $handler.Dispose()
}
if ($failed) { exit 1 }
