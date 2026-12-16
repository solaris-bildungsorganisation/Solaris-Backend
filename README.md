<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Real-Time Notifications (N4)

In-app real-time notifications are delivered over private **Laravel Reverb** channels.

### Connection & Authentication

- **Channel Name (Client-side):** `private-users.{uuid}`
- **Broadcast Channel (Backend):** `users.{uuid}` (automatically prefixed with `private-` by Laravel)
- **Auth Endpoint:** `POST /broadcasting/auth` (protected via `auth:sanctum` middleware)
- **Event Name:** `.notification.created`

### Example Payload

```json
{
    "id": "9d4f2a1b-1234-4567-89ab-abcdef123456",
    "category": "account",
    "type": "account.verification_code",
    "title": "Verification Code",
    "body": "A verification code was requested.",
    "action_url": null,
    "read_at": null,
    "created_at": "2026-11-20T18:00:00.000000Z",
    "unread_count": 3
}
```

### Frontend Usage (Laravel Echo)

```js
Echo.private(`users.${user.uuid}`).listen(
    ".notification.created",
    (payload) => {
        console.log(payload, payload.unread_count);
    },
);
```

### Local Development Setup

Ensure the following variables are configured in your local `.env` file, then start the Reverb server:

```env
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=
REVERB_APP_KEY=
REVERB_APP_SECRET=
REVERB_HOST="localhost"
REVERB_PORT=8080
REVERB_SCHEME=http
```

```bash
php artisan reverb:start
```

## Demo data seeder

`DemoDataSeeder` is opt-in and is not called by the normal `db:seed` command. It creates fictional `.test` users for every RBAC role, two organizations with memberships and invitations, in-app notifications, success stories in each workflow state, and region-change requests in every state. It is idempotent and refuses to run when `APP_ENV=production`.

For local development only, set this shared password in your untracked `.env` file:

```env
DEMO_DATA_PASSWORD=DemoOnly!2026
```

Run it manually:

```bash
php artisan db:seed --class=DemoDataSeeder
```

All generated contact details use reserved `.test` addresses and all story content is fictional. Do not use real personal data.
