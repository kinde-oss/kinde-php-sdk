# Kinde PHP SDK Framework Integration

This document outlines the approach for bringing the Kinde PHP SDK up to date with other SDKs by providing framework-specific implementations.

## Current State

The current PHP SDK provides a low-level `KindeClientSDK` class that developers must manually integrate into their applications. This requires:

1. Manual route creation for login, callback, register, and logout
2. Manual session management
3. Manual middleware creation for authentication checks
4. Manual configuration setup

## Proposed Solution

Create framework-specific packages that provide ready-to-use authentication handlers, similar to other Kinde SDKs.

## Framework Integrations

### 1. Laravel Package (Priority)

**Package Name**: `kinde-oss/kinde-auth-php`

**Features**:
- ✅ Service provider for dependency injection
- ✅ Middleware for route protection
- ✅ Configuration publishing
- ✅ Session management
- ✅ Built-in Laravel framework integration
- ✅ Automatic route registration

**Usage**:
```bash
composer require kinde-oss/kinde-auth-php
```

**Register the service provider** (the package is not auto-discovered).

Laravel 11 and later, in `bootstrap/providers.php`:
```php
return [
    App\Providers\AppServiceProvider::class,
    Kinde\KindeSDK\Frameworks\Laravel\KindeServiceProvider::class,
];
```

Laravel 10 and earlier, in `config/app.php`:
```php
'providers' => [
    // ... other providers
    Kinde\KindeSDK\Frameworks\Laravel\KindeServiceProvider::class,
],
```

**Publish the configuration:**
```bash
php artisan vendor:publish --tag=kinde-config
```

**Register the `kinde.auth` middleware alias.**

Laravel 11 and later, in `bootstrap/app.php`:
```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->alias([
        'kinde.auth' => \Kinde\KindeSDK\Frameworks\Laravel\Middleware\KindeAuthMiddleware::class,
    ]);
})
```

Laravel 10 and earlier, in `app/Http/Kernel.php`:
```php
protected $middlewareAliases = [
    // ... other middleware
    'kinde.auth' => \Kinde\KindeSDK\Frameworks\Laravel\Middleware\KindeAuthMiddleware::class,
];
```

**Routes**:

The service provider registers the auth routes under `/auth/*` in the `web` middleware group. The prefix is fixed. The auth controller redirects to routes named `home` and `dashboard`, so your application must define both.

**Configuration**:
```php
// config/kinde.php
return [
    'domain' => env('KINDE_DOMAIN'),
    'client_id' => env('KINDE_CLIENT_ID'),
    'client_secret' => env('KINDE_CLIENT_SECRET'),
    'redirect_uri' => env('KINDE_REDIRECT_URI'),
    'logout_redirect_uri' => env('KINDE_LOGOUT_REDIRECT_URI'),
    'grant_type' => env('KINDE_GRANT_TYPE', 'authorization_code'),
    'scopes' => env('KINDE_SCOPES', 'openid profile email offline'),
];
```

> **Security Note**: Environment variables are only accessible to server-side code (controllers, services, etc.) and are not available to client-side code or public assets. This ensures that sensitive configuration like `KINDE_CLIENT_SECRET` remains secure and is never exposed to the browser.

**Route Protection**:
```php
Route::middleware('kinde.auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index']);
});

// With permission check
Route::middleware('kinde.auth:read:users')->group(function () {
    Route::get('/users', [UserController::class, 'index']);
});
```

**Login and logout links**:
```blade
<a href="{{ route('kinde.login') }}">Sign in with Kinde</a>
<a href="{{ route('kinde.logout') }}">Sign out</a>
```

### 2. CodeIgniter Integration

**Package Name**: `kinde-oss/kinde-auth-php`

**Features**:
- ✅ Built-in CodeIgniter controller for authentication
- ✅ Automatic route handling for login, callback, logout
- ✅ Session management
- ✅ User profile access
- ✅ Organization management
- ✅ Portal integration

**Usage**:
```bash
composer require kinde-oss/kinde-auth-php
```



**Register routes in `app/Config/Routes.php`:**
```php
$routes->get('auth/login', '\Kinde\KindeSDK\Frameworks\CodeIgniter\KindeAuthController::login');
$routes->get('auth/callback', '\Kinde\KindeSDK\Frameworks\CodeIgniter\KindeAuthController::callback');
$routes->get('auth/logout', '\Kinde\KindeSDK\Frameworks\CodeIgniter\KindeAuthController::logout');
$routes->get('auth/register', '\Kinde\KindeSDK\Frameworks\CodeIgniter\KindeAuthController::register');
$routes->get('auth/create-org', '\Kinde\KindeSDK\Frameworks\CodeIgniter\KindeAuthController::createOrg');
$routes->get('auth/user-info', '\Kinde\KindeSDK\Frameworks\CodeIgniter\KindeAuthController::userInfo');
$routes->get('auth/portal', '\Kinde\KindeSDK\Frameworks\CodeIgniter\KindeAuthController::portal');
```

**Configuration**:
Set environment variables in your `.env` file:
```env
KINDE_DOMAIN=your-domain.kinde.com
KINDE_CLIENT_ID=your_client_id
KINDE_CLIENT_SECRET=your_client_secret
KINDE_REDIRECT_URI=http://localhost:8080/auth/callback
KINDE_LOGOUT_REDIRECT_URI=http://localhost:8080/
KINDE_GRANT_TYPE=authorization_code
KINDE_SCOPES=openid profile email offline
```

**Usage in Views**:
```php
<!-- Login button -->
<a href="<?= base_url('auth/login') ?>" class="btn btn-primary">
    Login with Kinde
</a>

<!-- User info display -->
<?php if (session()->get('kinde_authenticated')): ?>
    <div>Welcome, <?= session()->get('kinde_user')->given_name ?></div>
    <a href="<?= base_url('auth/portal') ?>" class="btn btn-primary">Manage Account</a>
    <a href="<?= base_url('auth/logout') ?>" class="btn btn-danger">Logout</a>
<?php endif; ?>
```

### 3. Symfony Integration

**Package Name**: `kinde-oss/kinde-auth-php`

**Features**:
- ✅ Built-in Symfony controller for authentication
- ✅ Attribute-based routing
- ✅ Direct file-based routing
- ✅ Session management
- ✅ User profile access
- ✅ Organization management
- ✅ Portal integration
- ✅ Security voter for permission checks

**Requirements**: Symfony 6.4 or later. The controller's routes are declared with `#[Route]` attributes.

**Usage**:
```bash
composer require kinde-oss/kinde-auth-php
```

**Register routes in `config/routes.yaml`:**
```yaml
controllers:
    resource:
        path: ../src/Controller/
        namespace: App\Controller
    type: attribute
```

**Create `config/routes/kinde_sdk.yaml`:**
```yaml
kinde_sdk:
    resource: 'Kinde\KindeSDK\Frameworks\Symfony\KindeAuthController'
    type: attribute
```

**Register the SDK client and the controller as services:**

The route import does not register the controller as a service. Its constructor needs `KindeClientSDK`, so register both as services, or requests to the `/auth/*` routes fail:

```yaml
# config/services.yaml
services:
    Kinde\KindeSDK\KindeClientSDK:
        arguments:
            $domain: '%env(KINDE_DOMAIN)%'
            $clientId: '%env(KINDE_CLIENT_ID)%'
            $clientSecret: '%env(KINDE_CLIENT_SECRET)%'
            $redirectUri: '%env(KINDE_REDIRECT_URI)%'
            $logoutRedirectUri: '%env(KINDE_LOGOUT_REDIRECT_URI)%'

    Kinde\KindeSDK\Frameworks\Symfony\KindeAuthController:
        autowire: true
        autoconfigure: true
```

The grant type and scopes are not bound here. They default to `authorization_code` and `openid profile email offline`. To change them, set `KINDE_GRANT_TYPE` and `KINDE_SCOPES` in your `.env` file; the SDK reads them from `$_ENV`, which Symfony fills from `.env`.

**Routes and templates your application must provide:**

The controller redirects to routes named `home` and `dashboard`, so your application must define both. `home` is used after logout and on errors, and `dashboard` after a successful login. The `/auth/user-info` route renders `kinde/user-info.html.twig` from your application's templates.

**Configuration**:
Set environment variables in your `.env` file:
```env
KINDE_DOMAIN=your-domain.kinde.com
KINDE_CLIENT_ID=your_client_id
KINDE_CLIENT_SECRET=your_client_secret
KINDE_REDIRECT_URI=http://localhost:8000/auth/callback
KINDE_LOGOUT_REDIRECT_URI=http://localhost:8000/
KINDE_GRANT_TYPE=authorization_code
KINDE_SCOPES=openid profile email offline
```

**Usage in Twig Templates**:
```twig
{# Login button #}
<a href="{{ path('kinde_login') }}" class="btn btn-primary">
    Login with Kinde
</a>

{# User info display #}
{% if app.session.get('kinde_authenticated') %}
    <div>Welcome, {{ app.session.get('kinde_user').given_name }}</div>
    <a href="{{ path('kinde_portal') }}" class="btn btn-primary">Manage Account</a>
    <a href="{{ path('kinde_logout') }}" class="btn btn-danger">Logout</a>
{% endif %}
```

