# P2P Protocol Technical Specification

## Overview

The Atomaton Web OS implements a decentralized peer-to-peer networking protocol using a trust-based gossip system with 3 degrees of separation. This specification details the protocol architecture, message formats, security mechanisms, and operational procedures.

## Protocol Architecture

### Core Components

1. **Gossip Protocol**: Information propagation through trusted peer networks
2. **Trust System**: Reputation-based access control and resource allocation
3. **Signaling Layer**: Laravel Reverb for WebSocket-based real-time communication
4. **Transport Layer**: HTTP/HTTPS for peer-to-peer communication
5. **Discovery System**: Peer discovery and network bootstrap

### Design Principles

- **Trust-Based**: All interactions governed by reputation scores
- **Decentralized**: No central authority or single point of failure
- **Efficient**: 3 degrees of separation limits network load for LAMP hosting
- **Secure**: End-to-end encryption and authentication
- **Scalable**: Designed for shared hosting environments

## Gossip Protocol

### Protocol Parameters

```php
'gossip_protocol' => [
    'enabled' => true,
    'ttl' => 3600,           // 1 hour message lifetime
    'max_hops' => 3,         // 3 degrees of separation
    'fan_out' => 5           // Forward to 5 peers maximum
]
```

### Message Flow

1. **Initiation**: Peer creates gossip message with type and payload
2. **Verification**: Recipient verifies message signature and reputation
3. **Propagation**: Valid messages forwarded to trusted peers
4. **Termination**: Messages expire after TTL or max hops reached

### Message Types

#### Peer Discovery

```json
{
  "type": "peer_discovery",
  "from_peer_id": "user_uuid",
  "location": "geographic_region",
  "timestamp": 1716240000,
  "reputation_token": "sha256_hash",
  "known_peers": ["peer_id_1", "peer_id_2", ...]
}
```

#### Resource Request

```json
{
  "type": "resource_request",
  "from_peer_id": "user_uuid",
  "resource_id": "resource_uuid",
  "timestamp": 1716240000,
  "reputation_token": "sha256_hash",
  "requested_capabilities": ["file_sharing", "streaming"]
}
```

#### Reputation Update

```json
{
  "type": "reputation_update",
  "from_peer_id": "user_uuid",
  "target_peer_id": "target_uuid",
  "timestamp": 1716240000,
  "reputation_change": 0.5,
  "reason": "successful_resource_sharing"
}
```

### Message Verification

**Required Fields:**

- `type`: Message type identifier
- `timestamp`: Unix timestamp for message age validation
- `from_peer_id`: Originating peer identifier

**Validation Rules:**

- Message age < 1 hour (3600 seconds)
- Sender reputation score ≥ 10.0
- Valid message signature
- Proper message structure

## Trust System

### Reputation Scoring

**Reputation Score Range:** 0.0 to 100.0

**Access Levels:**

- **Score 10.0+**: Full network access and resource sharing
- **Score 5.0-9.9**: Limited access, restricted resource sharing
- **Score <5.0**: Restricted access, read-only permissions

### Reputation Token Generation

```php
function generateReputationToken(ReputationScore $reputation): string
{
    return hash('sha256', json_encode([
        'score' => $reputation->score,
        'timestamp' => now()->timestamp,
        'user_id' => $reputation->successfulTasks + $reputation->failedTasks
    ]));
}
```

### Reputation Factors

**Positive Contributions:**

- Successful resource sharing (+0.1 to +1.0)
- Reliable network participation (+0.05 to +0.5)
- Quality content contributions (+0.2 to +1.0)
- Positive peer interactions (+0.1 to +0.5)

**Negative Factors:**

- Failed resource sharing attempts (-0.1 to -0.5)
- Network unavailability (-0.2 to -1.0)
- Malicious behavior (-1.0 to -5.0)
- Policy violations (-2.0 to -10.0)

## Peer Discovery

### Bootstrap Process

1. **Initial Connection**: Connect to configured bootstrap nodes
2. **Peer Exchange**: Request known peers from bootstrap nodes
3. **Reputation Filtering**: Filter peers by minimum reputation threshold
4. **Local Storage**: Cache discovered peers for future use

### Discovery Algorithm

```php
function discoverPeers(string $userId, string $location): array
{
    // Get user and verify P2P access
    $user = userRepository->findById($userId);
    if (!$user->canAccessP2P()) {
        throw new Exception('User not authorized for P2P discovery');
    }

    // Get known peers from cache or database
    $knownPeers = getKnownPeers();

    // Create gossip message for peer discovery
    $gossipMessage = [
        'type' => 'peer_discovery',
        'from_peer_id' => $userId,
        'location' => $location,
        'timestamp' => now()->timestamp,
        'reputation_token' => generateReputationToken($user->reputation),
        'known_peers' => array_map(fn($peer) => $peer->id, $knownPeers)
    ];

    // Propagate to known peers
    propagateGossipMessage($gossipMessage, $knownPeers);

    // Update local peer knowledge
    updatePeerKnowledge($gossipMessage);

    return [
        'message' => 'Peer discovery initiated',
        'peers_contacted' => count($knownPeers),
        'gossip_id' => uniqid()
    ];
}
```

## Resource Sharing

### Resource Discovery

**Process:**

1. Peer requests resource from network
2. Gossip protocol propagates request to trusted peers
3. Peers with resource respond with availability
4. Requesting peer selects best source based on:
   - Reputation score
   - Network latency
   - Resource availability
   - Geographic proximity

### Resource Transfer

**Protocol:**

1. **Handshake**: Establish secure connection with source peer
2. **Authentication**: Verify peer identity and reputation
3. **Transfer**: Direct peer-to-peer file transfer
4. **Verification**: Validate file integrity and authenticity
5. **Confirmation**: Update reputation scores for both parties

### Permission System

**Permission Levels:**

- **Public**: Available to all users with reputation ≥ 10.0
- **Private**: Only accessible to resource owner
- **Collaborative**: Shared with specific users or groups

**Access Control:**

- Resource ownership verification
- Permission level checking
- Reputation threshold validation
- Geographic filtering (optional)

## Security Mechanisms

### Authentication

**Passkey (FIDO2) Authentication:**

- Hardware-backed security keys
- Biometric authentication support
- Phishing-resistant protocol
- Zero-knowledge identity proofs

### Message Security

**Encryption:**

- End-to-end encryption for sensitive data
- TLS 1.3 for transport layer security
- AES-256-GCM for data encryption

**Message Integrity:**

- Digital signatures for message authentication
- Hash-based message verification
- Timestamp validation to prevent replay attacks

### Network Security

**Rate Limiting:**

- 60 requests per minute per peer
- Exponential backoff for repeated failures
- IP-based throttling for abuse prevention

**Access Control:**

- Reputation-based access thresholds
- Geographic filtering options
- IP whitelisting capabilities

## Network Topology

### 3 Degrees of Separation

**Rationale:**

- Prevents network overload on shared LAMP hosting
- Limits message propagation depth
- Reduces unnecessary network traffic
- Maintains efficiency in resource-constrained environments

**Implementation:**

- Each message includes hop counter
- Messages discarded after 3 hops
- Fan-out limited to 5 peers per hop
- TTL of 1 hour for message expiration

### Peer Selection

**Selection Criteria:**

1. Reputation score (primary factor)
2. Geographic proximity
3. Network latency
4. Resource availability
5. Historical reliability

**Load Balancing:**

- Distribute requests across high-reputation peers
- Avoid overloading single peers
- Adaptive selection based on network conditions

## Configuration

### Network Settings

```php
'network' => [
    'discovery' => [
        'protocol' => 'gossip',
        'interval' => 300,        // 5 minutes
        'max_peers' => 50,
        'timeout' => 10,         // seconds
        'retry_attempts' => 3,
        'retry_delay' => 5        // seconds
    ],
    'communication' => [
        'protocol' => 'http',
        'timeout' => 30,         // seconds
        'max_connections' => 100,
        'rate_limit' => 60,      // requests per minute
        'buffer_size' => 8192    // bytes
    ],
    'security' => [
        'encryption_required' => true,
        'authentication_required' => true,
        'certificate_validation' => true,
        'max_connection_age' => 3600,  // 1 hour
        'rate_limiting' => true,
        'ip_whitelist' => []
    ]
]
```

### Resource Sharing Settings

```php
'resource_sharing' => [
    'enabled' => true,
    'auto_discovery' => true,
    'cache_ttl' => 600,              // 10 minutes
    'max_shared_resources' => 1000,
    'permission_levels' => ['public', 'private', 'collaborative'],
    'max_file_size' => 104857600,    // 100MB
    'allowed_extensions' => ['pdf', 'doc', 'docx', 'txt', 'md', 
                            'jpg', 'jpeg', 'png', 'gif', 
                            'mp4', 'webm', 'mp3', 'wav', 'zip']
]
```

## Performance Considerations

### Scalability Targets

- **Concurrent peers**: 10,000+ per server instance
- **Connection establishment**: <500ms average
- **Data throughput**: 100MB+ per peer connection
- **Memory usage**: <50MB per 1000 active peers
- **Network efficiency**: Optimized for LAMP hosting constraints

### Optimization Strategies

**Connection Management:**

- Connection pooling for HTTP requests
- Adaptive timeout based on network conditions
- Lazy loading of peer metadata
- Edge caching of reputation scores

**Message Propagation:**

- Intelligent fan-out based on peer reliability
- Message deduplication to prevent loops
- Priority queuing for urgent messages
- Batch processing for bulk operations

**Resource Sharing:**

- Chunked file transfers for large files
- Progressive loading for media content
- Compression for text-based resources
- CDN integration for popular resources

## Error Handling

### Common Error Scenarios

**Peer Unreachable:**

- Mark peer as unhealthy temporarily
- Retry with exponential backoff
- Remove from active peer list after repeated failures
- Update reputation score accordingly

**Message Verification Failure:**

- Silently drop invalid messages
- Log verification failures for monitoring
- Ban peers with repeated verification failures
- Alert administrators for suspicious patterns

**Resource Transfer Failure:**

- Automatic retry with fallback sources
- Partial transfer support for resumability
- Timeout handling for stalled transfers
- User notification for critical failures

### Monitoring and Logging

**Key Metrics:**

- Peer discovery success rate
- Message propagation latency
- Resource transfer success rate
- Reputation score distribution
- Network traffic patterns

**Log Levels:**

- **INFO**: Normal operations, peer discoveries
- **WARN**: Retries, temporary failures
- **ERROR**: Failed operations, verification failures
- **CRITICAL**: Security incidents, system failures

## Implementation Notes

### Laravel Integration

**Service Classes:**

- `GossipProtocolUseCase`: Core gossip protocol implementation
- `PeerRepository`: Peer data management
- `UserRepository`: User data and reputation management
- `ReputationScore`: Reputation calculation and validation

**API Endpoints:**

- `POST /api/p2p/gossip`: Receive gossip messages
- `POST /api/p2p/discover`: Initiate peer discovery
- `POST /api/p2p/resource-request`: Request shared resources
- `GET /api/p2p/peers`: Get known peer list

### Database Schema

**Peers Table:**

- `id`: UUID primary key
- `user_id`: Foreign key to users
- `url`: Peer endpoint URL
- `reputation_score`: Current reputation (0.0-100.0)
- `last_seen`: Timestamp of last activity
- `status`: Peer status (active, inactive, unhealthy)

**Reputation History Table:**

- `id`: UUID primary key
- `peer_id`: Foreign key to peers
- `score_change`: Reputation delta
- `reason`: Change reason
- `timestamp`: When change occurred

## Future Enhancements

### Planned Features

1. **Advanced Routing**: Implement more sophisticated peer selection algorithms
2. **Mesh Networks**: Support for more complex network topologies
3. **Mobile Optimization**: Enhanced performance for mobile peers
4. **AI-Based Trust**: Machine learning for reputation scoring
5. **Quantum Resistance**: Post-quantum cryptography support

### Scalability Improvements

1. **Hierarchical Networks**: Multi-level network organization
2. **Load Balancing**: Advanced load distribution algorithms
3. **Caching Layers**: Multi-tier caching for popular resources
4. **Compression**: Advanced compression for bandwidth optimization

---

**Document Version**: 1.0  
**Last Updated**: May 20, 2026  
**Protocol Version**: 1.0  
**For Atomaton Web OS Version**: 1.0
