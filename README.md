# TendrilMesh Node

`tendrilmesh-node` is the public-facing Laravel application for a TendrilMesh mesh
node. It renders site definitions, serves content and account APIs, broadcasts
real-time updates, and participates in P2P reputation and gossip protocols.

## Requirements

- PHP 8.3+
- Composer
- Node.js and npm
- The local `../tendrilmesh-core` package

## Setup

```bash
composer setup
php artisan migrate
php artisan serve
```

`composer setup` installs PHP and npm dependencies, creates `.env`, generates
the application key, migrates the database, and builds frontend assets.
Configure database, mail, WebSocket, and node-specific values in `.env`.

## Development

```bash
composer run dev
composer test
```

The development command runs the Laravel server, queue listener, Pail log
viewer, and Vite asset watcher.

## P2P and Realtime

```bash
php artisan gossip:tick
```

Configure Laravel Reverb and its broadcast credentials for live chat and
realtime site updates. API behavior is documented in
[`docs/API/README.md`](../../docs/API/README.md) and
[`docs/API/openapi.yaml`](../../docs/API/openapi.yaml).

## Related Projects

- [`tendrilmesh-core`](../tendrilmesh-core) - shared trust, reputation, and protocol code
- [`tendrilmesh-control`](../tendrilmesh-control) - network administration application
- [`tendrilmesh-frontend`](../tendrilmesh-frontend) - Dart/WASM public and account apps
- [`tendrilmesh-control-mobile`](../tendrilmesh-control-mobile) - fleet operator client
