# Trellis Node

A **lightweight Trellis mesh node**. Plain PHP (no framework), depends on
`trellis-core`. Deployable to a LAMP host, VPS, or container.

A node:
- Serves compiled WASM frontends and static assets for its assigned sites.
- Serves **content-addressed assets** (`GET /api/p2p/resource/{sha256}`) to peers.
- Participates in the **P2P gossip mesh** (receives + fans discovery messages).
- Registers with and reports to a **control server**.

The heavy administrative surface (dashboard, user management, wizard, analytics)
lives only in `trellis-control`. A node is intentionally minimal.

## Requirements

- PHP 8.3+
- Composer

## Install

```bash
composer install
cp .env.example .env
# edit .env — set TRELLIS_CONTROL_URL and TRELLIS_SIGNING_KEY
```

`TRELLIS_SIGNING_KEY` **must** match the control server's signing key (derived
from its `APP_KEY`) so reputation tokens and gossip signatures verify across the
mesh.

## Run

```bash
# Serve HTTP (WASM + assets + inbound gossip)
composer serve                 # php -S 0.0.0.0:3000 -t public

# Register with the control server
bin/node register

# Run a gossip tick (schedule this every ~5 min via cron/systemd timer)
bin/node gossip:tick

# List known peers
bin/node peers
```

### Example cron entry

```
*/5 * * * *  cd /srv/trellis-node && bin/node gossip:tick >> storage/logs/gossip.log 2>&1
```

## Structure

```
trellis-node/
├── bin/node              # CLI (register, gossip:tick, peers)
├── public/index.php      # HTTP front controller
├── src/
│   ├── Bootstrap.php     # wires collaborators (no container)
│   ├── Config/           # NodeConfig (env-driven)
│   ├── Http/             # Kernel (tiny router) + Response
│   ├── Assets/           # AssetServer (WASM + content-addressed)
│   ├── Gossip/           # GossipClient (uses trellis-core)
│   └── Reporting/        # ControlClient (hello, fetchPeers)
└── storage/
    ├── wasm/             # deployed frontend/dashboard bundles
    └── assets/           # content-addressed assets (filename = sha256)
```

## Relationship to other projects

- **trellis-core** — shared gossip/reputation/trust logic (Composer dependency).
- **trellis-control** — the control server this node registers with.
- **trellis-frontend** — produces the WASM bundles this node serves.
