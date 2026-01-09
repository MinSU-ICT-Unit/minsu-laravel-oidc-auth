# Integration Guide

This guide explains how to integrate the Laravel OIDC Auth package into your existing project or use it in a new project.

## Step 1: Install the Package Locally (For Development)

Since this is currently a local package, add it to your `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "./packages/minsu/laravel-oidc-auth"
        }
    ],
    "require": {
        "minsu/laravel-oidc-auth": "@dev"
    }
}
```

Then run:

```bash
composer require minsu/laravel-oidc-auth:@dev
```

## Step 2: Publish Configuration

```bash
php artisan vendor:publish --tag=oidc-auth-config
```

This will create `config/oidc-auth.php`. Update it or use environment variables.

## Step 3: Update Environment Variables

Update your `.env` file to use the new OIDC prefix (or keep using IAM_ prefix for backward compatibility):

```env
# OIDC Configuration (new format)
OIDC_BASE_URL=http://your-iam-server.com
OIDC_REALM=master
OIDC_CLIENT_ID=your-client-id
OIDC_CLIENT_SECRET=your-client-secret
OIDC_REDIRECT_URI=/oidc/callback
OIDC_POST_LOGOUT_REDIRECT_URI=/
OIDC_SCOPE=openid profile email

# Package Configuration
OIDC_USER_MODEL=App\Models\User
OIDC_REDIRECT_AFTER_LOGIN=dashboard
OIDC_REDIRECT_AFTER_LOGOUT=/
```

**Note:** The package also supports the old `IAM_*` prefix for backward compatibility.

## Step 4: Publish and Run Migrations (if needed)

If you haven't run the migrations yet:

```bash
php artisan vendor:publish --tag=oidc-auth-migrations
php artisan migrate
```

## Step 5: Update Your Routes (Optional)

The package automatically registers routes at `/oidc/*` if `OIDC_ENABLE_ROUTES=true`.

If you had custom routes, you can either:
- Remove them and use the package routes, OR
- Set `OIDC_ENABLE_ROUTES=false` and keep your custom routes

## Step 6: Update Service References

If you're updating from the old implementation, update any direct service references:

**Before:**
```php
use App\Services\OidcService;
$service = app(OidcService::class);
```

**After:**
```php
use Minsu\LaravelOidcAuth\Services\OidcService;
$service = app(OidcService::class);
```

## Step 7: Update Controller References

**Before:**
```php
use App\Http\Controllers\Auth\OidcController;
```

**After:**
```php
use Minsu\LaravelOidcAuth\Http\Controllers\Auth\OidcController;
```

Or use the package routes directly.

## Step 8: Update Middleware References

**Before:**
```php
use App\Http\Middleware\ValidateOidcToken;
```

**After:**
```php
use Minsu\LaravelOidcAuth\Http\Middleware\ValidateOidcToken;
```

## Migration from Existing Implementation

If you're migrating from the existing `App\Services\OidcService` implementation:

1. **Backup your existing files** (they're still in `app/` directory)
2. **Update all references** to use the package namespace
3. **Remove old files** after confirming everything works:
   - `app/Services/OidcService.php`
   - `app/Http/Controllers/Auth/OidcController.php`
   - `app/Http/Middleware/ValidateOidcToken.php`
   - `config/iam.php` (if you want to use only `oidc-auth.php`)

## Publishing as a Composer Package

To publish this package to Packagist or a private repository:

1. **Create a Git repository** for the package
2. **Update composer.json** with repository information
3. **Tag a release**: `git tag v1.0.0 && git push --tags`
4. **Submit to Packagist** or configure your private repository

For private repositories, add to `composer.json`:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/your-org/laravel-oidc-auth"
        }
    ]
}
```

Then install with:

```bash
composer require minsu/laravel-oidc-auth
```

## Testing

After integration, test the following:

1. **Login flow**: Visit `/oidc` and complete authentication
2. **Callback**: Verify callback handles tokens correctly
3. **Logout**: Test logout redirects properly
4. **User creation**: Verify new users are created correctly
5. **User update**: Verify existing users are updated

## Troubleshooting

### Package not found

Run `composer dump-autoload` after adding the package.

### Routes not registering

Check that `OIDC_ENABLE_ROUTES=true` in your `.env` file.

### Config not found

Publish the config: `php artisan vendor:publish --tag=oidc-auth-config`

### Migration errors

If migrations fail, check that the columns don't already exist. The migrations include checks for existing columns.