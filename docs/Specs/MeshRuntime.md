# Mesh Runtime Contract (Workstream W.0)

Status: **contract — normative for W.1–W.9**. This document defines the
actor model, authority boundaries, state classes, protocol envelopes,
delivery semantics, and failure behavior that the distributed runtime
must implement. It supersedes the aspirational parts of
[`P2PProtocol.md`](P2PProtocol.md) (which describes the original
Atomaton design) wherever they conflict with shipped behavior; the
shipped gossip implementation (`GossipMessage`, `GossipValidator`,
`GossipClient`, `/api/p2p/*`) is the baseline this contract evolves.

Non-goals, restated: the runtime is **not** a central database, does
**not** require TendrilMesh-Control at runtime, and does **not** claim
that software alone creates correct governance. Each node remains
sovereign over its own identities, records, policy, and local
operations.

---

## 1. Actor model

The mesh distinguishes seven actor classes. Confusing them is the
primary source of authority bugs; every protocol message and every
state record names exactly which classes it involves.

| Actor | Identity anchor | Lifetime | Mesh visibility |
|---|---|---|---|
| **Node** | Node keypair (W.1) + stable `node_id` | Persistent | Fully addressable peer |
| **Peer** | A node's *mesh* identity — one active peer identity per node in v1; a node may hold several retired/standby identities | Persistent, rotatable | Addressable endpoint + trust subject |
| **Organization** | Node-local org record; carries an org-scoped actor ref when it speaks on the mesh | Persistent | Opaque ref + display metadata only |
| **Member** (user/account) | Node-local user record; mesh sees an opaque `actor_ref` (e.g. `tuid`) | Persistent | Never addressable directly; reached via its node |
| **Device** | Client device key (e2ee device keys, X.10 scheme-tagged) | Rotatable | Endpoint for recipient-only payloads |
| **Service** | Named capability endpoint on a node (e.g. `bulletin.federated`, `village.presence`) | Persistent, versioned | Discoverable by capability |
| **Workload** | Ephemeral signed task instance (W.5) | Bounded by lease/deadline | Not addressable; scheduled by capability |

Rules:

- The mesh routes to **peers**, never to users. A member on node A is
  reached only through node A's peer identity.
- `actor_ref` values are node-scoped and opaque to other nodes. They
  MUST NOT be interpreted outside the issuing node's authority domain.
- A device is not a peer. Devices terminate end-to-end encrypted
  payloads; they do not originate mesh envelopes.
- Workloads inherit *no* ambient authority. A workload's authority is
  exactly the intersection of its signed capability grant and the
  submitter's authority on the executing node (W.5, W.7).

## 2. Authority separation

Six distinct authority axes. The runtime MUST keep them separate; no
single score or key may collapse them.

1. **Node authority** — sovereign control of local records, member
   data, configuration, and policy. Absolute within the node's domain.
2. **Organization authority** — delegated by node authority to an org
   scope (roles, permissions, content). Cannot exceed node authority.
3. **Actor authentication** — proof that a request comes from a
   claimed member/device *on this node*. Local sessions, tokens, and
   e2ee device keys. The mesh never authenticates users.
4. **Peer trust** — per-peer-relationship evidence: has this peer
   behaved as claimed, before? Local to each node's trust store;
   never a global score, never shared verbatim.
5. **Resource trust** — per-resource/per-manifest evidence attached to
   content-addressed objects (origin attestation, replication history,
   revocation state). Independent of peer trust.
6. **Capability authorization** — signed, scoped, expiring grants that
   authorize a specific remote operation (W.5/W.7). The only authority
   the runtime enforces on behalf of remote actors.

Reputation (the existing `ReputationCalculator`/`TrustProof` model)
is an **evidence input** to peer trust and governance decisions. It is
not itself an authority and MUST NOT be used as a bearer credential.

The shared gossip HMAC key (`TENDRILMESH_SIGNING_KEY`) is a bootstrap
artifact, not an identity. W.1 replaces it with per-peer keys; until
then, every node holding the shared key is, for signing purposes, the
same principal — the contract records this as a known, bounded
limitation (see §6, key compromise).

## 3. State classes

Every piece of mesh-visible state belongs to exactly one class. The
class determines ownership, replication, conflict authority, and what
happens on deletion.

### 3.1 Node-local (default)

Records that never leave the node: users, sessions, ledgers, orders,
appointments, local config, secrets. No protocol surface exists for
them. **Authority:** the node alone. **Conflict:** impossible — there
is one copy.

### 3.2 Federated

Node A is authoritative; peer nodes hold *opt-in derived replicas* for
read or limited interaction. Precedent: bulletin federation
(`bulletin_federation` site flag, `/api/social/bulletin/federated`,
namespaced `remote:<node>:<id>` merge) and template federation.

- **Ownership:** origin node owns the record; replicas are caches with
  provenance, not copies with equal authority.
- **Replication:** pull-based (peer fetches on schedule/event) or
  push-invalidate; either way the replica MUST carry origin node id +
  origin record id + origin version.
- **Conflict authority:** origin node wins by definition; replicas
  never originate conflicting writes. A divergent replica is a bug to
  surface, not a merge to perform.
- **Deletion/residency:** origin deletion propagates as a tombstone
  or replica expiry; replicas MUST honor removal. Residency is the
  origin node's choice — federation is opt-in per data type and per
  node (`bulletin_federation: true` is the pattern).
- **Audit:** origin node logs mutations; replicas log fetch/invalidate
  events only.

### 3.3 Replicated

Explicitly opted-in records that exist as *peer copies with shared
write authority under a declared conflict policy* (W.4). Reserved for
data types that genuinely need multi-writer mesh state — initially
expected to be rare (e.g. shared registries, cross-node rosters).

- **Ownership:** no single owner; each replica owns its local copy.
  Records carry `origin_node`, `owner_scope`, `version`, and causality
  metadata.
- **Conflict authority:** the *declared policy* for that data type
  (last-writer-wins with vector clock, CRDT merge, or manual
  resolution queue). Unresolvable conflicts MUST surface to operators,
  never silently pick a winner.
- **Deletion:** tombstones propagate; hard deletion requires all
  replicas to acknowledge or an explicit retention policy.
- **Audit:** every replica records merge decisions; conflicts are
  first-class audit events.

### 3.4 What is never replicated

Private user data, credentials, session tokens, e2ee private keys,
per-node secrets, and any record whose site-def does not opt in.
"Mesh-visible" is always an explicit property, never a default.

## 4. Protocol envelopes

### 4.1 Envelope

All mesh protocol traffic uses a versioned envelope. JSON over HTTPS
is the v1 serialization; the field contract is language-neutral so
Rhiz0me (Workstream V) and other peers can interoperate.

```json
{
  "v": 1,
  "class": "mailbox",
  "id": "sha256:...",
  "from": {
    "peer_id": "pk:ed25519:...",
    "node_id": "perilravine",
    "actor_ref": "tuid:...",
    "service": "optional-service-name"
  },
  "to": {
    "kind": "peer|broadcast|capability",
    "peer_id": "pk:ed25519:...",
    "capability": "optional:capability-tag"
  },
  "ts": 1734100000,
  "ttl": 86400,
  "hops": 0,
  "caps": ["tm.mailbox/1", "tm.discovery/1"],
  "body": {
    "encoding": "json|ciphertext-ref",
    "schema": "mailbox.send/1",
    "data": { }
  },
  "sig": {
    "alg": "ed25519",
    "key_id": "pk:ed25519:...",
    "sig": "base64url"
  },
  "receipt": {
    "transport": "optional:relay-accepted-at",
    "delivery": "optional:delivered-at"
  }
}
```

Field rules:

- `v` — envelope schema version. Implementations MUST reject `v` they
  do not understand unless the class is marked ignorable.
- `class` — top-level message class (§4.2). Unknown classes MUST be
  ignored without error to the sender (forward-compatible).
- `id` — sender-generated unique id; dedup key (§6 replay).
- `from.peer_id`/`sig.key_id` — the *originating* peer's signing key.
  A relay MUST NOT re-sign as origin; relay signatures, if any, go in
  `receipt.transport`, never in `sig`.
- `ts` — sender clock, advisory only (§6 clock skew).
- `ttl`/`hops` — bounded propagation; defaults per class.
- `caps` — protocol capabilities the sender supports; receivers use
  this for version negotiation, not for authorization.
- `body.schema` — per-class payload schema version, independent of
  envelope `v`.
- `body.encoding: "ciphertext-ref"` — payload is recipient-only
  encrypted (W.1); `data` then holds the KEM ciphertext + wrapped
  content, never plaintext.

### 4.2 Message classes

| Class | Purpose | Workstream | Default bounds |
|---|---|---|---|
| `discovery` | Peer announce/withdraw, capability advertisement | W.3 | ttl 24h, hops 3, fan-out 5 |
| `mailbox` | Store-and-forward application messages | W.2 | ttl per-class (default 7d), hops bounded by route, no gossip fan-out beyond route |
| `state-sync` | Federated/replicated record exchange, tombstones, snapshots | W.4 | per-data-type policy |
| `workload` | Capability-authorized remote work offers/results | W.5 | lease-bounded |
| `resource` | Content manifests, chunk availability, revocation | W.6 | manifest ttl, chunk ids |
| `governance` | Signed policy/config rollout, revocation lists, peer sanctions | W.7/W.8 | hop-bounded, high fan-out priority |

The existing gossip types map forward: `peer_discovery` → `discovery`,
`resource_request` → `resource` (manifest query), `reputation_update`
→ `governance` (evidence, not authority), `config_update` →
`governance`.

### 4.3 Delivery states

Every mailbox/workload message has an explicit delivery state
machine. These states are observable by operators and MUST be
reported accurately — relay acceptance is never delivery.

```
queued → dispatched → relay-accepted → delivered → application-acked
             │              │              │
             └── retry ─────┴── expired ───┴── dead-letter
                                    │
                              quarantined (poison)
```

- `relay-accepted` — a peer accepted forwarding responsibility.
  Transport-level only.
- `delivered` — the destination peer durably stored the message in
  its inbox. Still not application delivery.
- `application-acked` — the destination application consumed it
  (endpoint returned success). Only this state may be reported to the
  sender as "delivered".
- `dead-letter` — TTL expired or retry budget exhausted; visible to
  operator, never silently dropped.
- `quarantined` — failed validation repeatedly; held for operator
  review.

Transport receipts (`receipt.transport`) and application receipts
(`receipt.delivery`) are separate fields and separate semantics.

### 4.4 Versioning and compatibility

- Envelope `v` bumps on incompatible field changes. Minor additions
  are allowed within a `v` (receivers ignore unknown fields).
- `body.schema` versions independently; a node MAY support
  `mailbox.send/1` without supporting `mailbox.send/2`.
- `caps` advertises supported classes+schemas; peers negotiate the
  highest mutually supported `body.schema` per class.
- **Minimum implementation:** a conforming peer MUST implement
  `discovery` + `mailbox` + `governance`(revocation subset) to join
  the mesh; other classes are negotiated per capability.

## 5. Crypto posture

- **Peer identity (W.1):** per-peer ed25519 signing keys; signed peer
  attestations bind `peer_id → node_id → endpoint → capabilities →
  validity window`. Key rotation, revocation, and recovery are
  first-class lifecycle events carried in `governance` messages.
- **Payload protection:** recipient-only encryption for application
  bodies using the X.10 KEM-suite seam (`scheme:base64url` tags;
  ML-KEM suites register without protocol changes). Relays and
  intermediate peers see envelopes, never plaintext bodies.
- **Replay protection:** persistent `id` dedup per peer (§6) plus
  per-sender sequence/nonce windows for streaming classes.
- **Forward secrecy / key compromise:** epoch-keyed payload
  encryption where practical (e2ee epoch model is the precedent);
  revocation bounds the blast radius of a stolen peer key to its
  validity window plus in-flight grace.
- **Key custody:** private keys never appear in logs, diagnostics,
  gossip traces, public APIs, or backups in plaintext. Backups of key
  material are operator-managed, encrypted, and documented in the W.9
  runbooks.

## 6. Failure semantics (the contract callers rely on)

These are guarantees — or explicit non-guarantees — applications may
depend on.

| Condition | Guaranteed behavior |
|---|---|
| **Partition** | Outbound messages queue durably; delivery resumes on heal within TTL. No ordering guarantee across different paths. |
| **Peer offline** | Mailbox messages store-and-forward up to TTL; discovery marks peer stale after evidence threshold; no synchronous dependency on any single peer. |
| **Clock skew** | `ts` is advisory. Validity checks use sender-ts + receiver grace window (default ±300s, configurable). Expiry decisions prefer the *receiver's* clock against `ttl`, never raw `ts` comparisons alone. |
| **Restart** | Queues, dedup state, and inboxes are durable (W.2). In-flight HTTP attempts are abandoned and retried; at-least-once delivery within TTL. |
| **Replay** | A message `id` is accepted at most once per receiving peer, persistently (not in-memory). Replay of an old-but-valid signed message beyond its TTL is rejected. |
| **Revocation** | A revoked peer key stops being trusted at the receiver's processing time; in-flight messages already accepted remain valid (bounded by TTL). Revocation itself propagates via signed `governance` messages and SHOULD reach direct peers within one gossip interval. |
| **Key loss** | Losing a peer private key without recovery material = new `peer_id` (a new identity, not a silent takeover). Recovery uses pre-registered recovery attestations (W.1); until configured, there is no self-service recovery — that is deliberate. |
| **Compromised shared key (legacy)** | Until W.1 lands, the shared HMAC key means any mesh participant can forge any envelope. This is documented, bounded by mesh membership, and is the primary motivation for W.1 ordering. |
| **Duplicate delivery** | Applications MUST be idempotent on `id`; the runtime guarantees at-least-once, never exactly-once. `application-acked` is the only "done" signal. |
| **Ordering** | No global ordering. Per-sender-per-receiver streams MAY be ordered via sequence numbers; cross-stream ordering is not guaranteed. |
| **Control unavailable** | Established mesh operation continues: peer discovery falls back to last-known-good peer sets + mDNS/LAN discovery where configured; Control is a bootstrap/directory aid, never a runtime dependency. |

## 7. Boundary with existing systems

- **Gossip (today):** `peer_discovery` announce/fan-out becomes the
  `discovery` class; `GossipMessage`/`GossipValidator` evolve into the
  envelope codec + signature verification rather than being replaced
  wholesale. In-memory `seen` dedup is replaced by the persistent
  inbox/dedup store (W.2).
- **Federation (bulletin/templates/village):** remains federated-class
  state (§3.2); W.4's replicated-state machinery is NOT applied to it.
- **E2EE (X.10):** device-level encryption is orthogonal; mesh payload
  encryption (W.1) protects node-to-node bodies, e2ee protects
  user-to-user content inside them. They compose: an e2ee message can
  travel inside a `ciphertext-ref` mailbox body.
- **Control:** retains its directory/bootstrap/remote-admin roles.
  Nothing in this contract requires Control to route, store, or
  arbitrate mesh traffic.

## 8. Workstream mapping

| Contract section | Implemented by |
|---|---|
| §1 actor model, §4 envelopes | W.1 (identity/keys), W.2 (transport) |
| §2 authority separation | W.1, W.5, W.7 |
| §3 state classes | W.4 (replicated), existing federation (federated) |
| §4.3 delivery states | W.2 |
| §4.4 versioning | all of W.1–W.8 |
| §5 crypto posture | W.1, reuses X.10 KEM seam |
| §6 failure semantics | W.2 (queues), W.3 (partition), W.9 (verification) |

**W.0 exit:** this contract is reviewed and stable enough that W.1 can
start against it. Changes to §4/§6 after W.2 ships require a version
bump and migration note.
