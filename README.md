# TendrilMesh Node

`tendrilmesh-node` is the server-side core of a [TendrilMesh](https://github.com/peril-ravine/tendrilmesh-node) mesh
node: a Laravel application that renders site definitions, serves content
and account APIs, broadcasts real-time updates, and participates in P2P
reputation and gossip protocols.

It ships in two forms:

- **This repository** — a runnable Laravel application (the reference
  node). Clone it, `composer install`, configure `.env`, and serve.
- **A Composer package** (`bramblebushlabs/tendrilmesh-node`) — node
  instances consume it as a VCS dependency alongside
  [`tendrilmesh-core`](https://github.com/peril-ravine/tendrilmesh-core)
  to mount the node kernel inside their own Laravel app.

## Requirements

- PHP 8.5+
- Composer
- Node.js and npm (frontend asset builds)
- `pdo_sqlite` for the default file-backed store, or `pdo_mysql` /
  `pdo_pgsql` for server-database storage (see
  [`docs/Specs/DatabasePortability.md`](docs/Specs/DatabasePortability.md))

## Setup

```bash
git clone https://github.com/peril-ravine/tendrilmesh-node.git
cd tendrilmesh-node
composer setup
php artisan migrate
php artisan serve
```

`composer setup` installs PHP and npm dependencies, creates `.env`,
generates the application key, migrates the database, and builds
frontend assets. Configure database, mail, WebSocket, and node-specific
values in `.env` — see `.env.example` for the full contract, including
`TENDRILMESH_DB_DSN` for running the node stores on MySQL/Postgres
instead of SQLite.

Prebuilt Dart/WASM frontend bundles are committed under `public/wasm/`
— no Dart toolchain is needed to run the node.

## Development

```bash
composer run dev
composer test
```

The development command runs the Laravel server, queue listener, Pail
log viewer, and Vite asset watcher.

## P2P and Realtime

```bash
php artisan gossip:tick
```

Configure Laravel Reverb (or the polling fallback) for live chat and
realtime site updates. API behavior is documented in
[`docs/API/openapi.yaml`](docs/API/openapi.yaml).

## Documentation

- [`docs/Specs/`](docs/Specs/) — protocol and architecture specs
  (P2P protocol, trust system, mesh runtime, database portability,
  digital commons)
- [`docs/API/openapi.yaml`](docs/API/openapi.yaml) — HTTP API contract

## Related Projects

- [`tendrilmesh-core`](https://github.com/peril-ravine/tendrilmesh-core) — shared trust, reputation, and protocol code
- [`tendrilmesh-frontend`](https://github.com/peril-ravine/tendrilmesh-frontend) — Dart/WASM public and account apps
- [`tendrilmesh-perilravine`](https://github.com/peril-ravine/tendrilmesh-perilravine) — first production node instance (private)
