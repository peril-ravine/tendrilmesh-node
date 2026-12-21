# Trust System Technical Specification

## Overview

The Atomaton Web OS implements a comprehensive trust and reputation system to govern peer-to-peer interactions, resource sharing, and network participation. This specification details the trust calculation algorithms, reputation scoring mechanisms, and access control policies.

## Trust System Architecture

### Core Components

1. **Reputation Scoring**: Numerical representation of peer trustworthiness
2. **Trust Verification**: Cryptographic proof of trust relationships
3. **Access Control**: Permission system based on reputation thresholds
4. **Reputation Propagation**: Gossip-based reputation updates across network
5. **Decay Mechanism**: Time-based reputation adjustment for inactivity

### Design Principles

- **Transparency**: Clear rules for reputation calculation
- **Fairness**: Balanced reward/penalty system
- **Security**: Cryptographic verification of trust claims
- **Scalability**: Efficient calculation for large networks
- **Adaptability**: Dynamic adjustment based on network conditions

## Reputation Scoring

### Score Range and Meaning

**Score Range:** 0.0 to 100.0

**Access Levels:**

- **0.0 - 4.9**: Restricted access (read-only, limited functionality)
- **5.0 - 9.9**: Limited access (basic resource sharing, restricted features)
- **10.0 - 24.9**: Standard access (full resource sharing, standard features)
- **25.0 - 49.9**: Trusted access (priority resources, advanced features)
- **50.0 - 74.9**: Highly trusted (network leadership, moderation tools)
- **75.0 - 100.0**: Elite status (full administrative access, system influence)

### Initial Reputation

**New User Baseline:** 10.0

- Provides immediate access to core features
- Encourages positive participation
- Allows reputation building through activity

**System Bootstrap Nodes:** 50.0

- High initial trust for network infrastructure
- Enables peer discovery and network bootstrapping
- Subject to same reputation rules as other peers

## Reputation Calculation Algorithm

### Base Score Components

```php
class ReputationScore {
    public float $score;              // Current total score
    public int $successfulTasks;      // Count of successful interactions
    public int $failedTasks;         // Count of failed interactions
    public float $uptimePercentage;   // Network availability percentage
    public float $userSatisfaction;   // Average user rating (1.0-5.0)
    public int $networkContributions; // Count of positive contributions
}
```

### Calculation Formula

```
Reputation Score = Base Score + Activity Bonus + Reliability Bonus + Contribution Bonus - Penalty Score
```

#### Base Score (10.0)

- Initial reputation for all users
- Represents baseline trust in system

#### Activity Bonus (0.0 to +20.0)

```
Activity Bonus = (Successful Tasks / Total Tasks) × 20.0
```

- Rewards consistent successful interactions
- Maximum bonus when success rate is 100%

#### Reliability Bonus (0.0 to +15.0)

```
Reliability Bonus = (Uptime Percentage / 100) × 15.0
```

- Rewards network availability and reliability
- Maximum bonus for 100% uptime

#### Contribution Bonus (0.0 to +25.0)

```
Contribution Bonus = min(Network Contributions × 0.5, 25.0)
```

- Rewards positive contributions to network
- Capped at 25.0 to prevent gaming

#### Penalty Score (0.0 to -50.0)

- Accumulated from negative behaviors
- Can reduce score below initial baseline
- Detailed penalty structure below

## Reputation Factors

### Positive Factors

#### Successful Resource Sharing (+0.1 to +1.0)

- **Small files (<1MB)**: +0.1 per successful transfer
- **Medium files (1-10MB)**: +0.3 per successful transfer
- **Large files (>10MB)**: +0.5 per successful transfer
- **Multiple recipients**: +0.2 additional per recipient

#### Reliable Network Participation (+0.05 to +0.5)

- **Daily active participation**: +0.05 per day
- **Weekly consistent uptime**: +0.3 bonus
- **Monthly perfect uptime**: +0.5 bonus
- **Helping network bootstrap**: +0.2 per new peer assisted

#### Quality Content Contributions (+0.2 to +1.0)

- **Text content (docs, posts)**: +0.2 per quality contribution
- **Media content (images, audio)**: +0.5 per quality contribution
- **Video content**: +0.8 per quality contribution
- **Educational resources**: +1.0 per high-quality resource

#### Positive Peer Interactions (+0.1 to +0.5)

- **Helpful responses**: +0.1 per helpful interaction
- **Conflict resolution**: +0.3 per successful resolution
- **Mentoring new users**: +0.5 per mentored user
- **Community building**: +0.2 per community event

### Negative Factors

#### Failed Resource Sharing Attempts (-0.1 to -0.5)

- **Transfer timeout**: -0.1 per timeout
- **Corrupted data**: -0.3 per corrupted transfer
- **Repeated failures**: -0.5 per pattern of failures
- **Abusive sharing**: -1.0 per abuse incident

#### Network Unavailability (-0.2 to -1.0)

- **Brief downtime (<1 hour)**: -0.2 per incident
- **Extended downtime (1-24 hours)**: -0.5 per incident
- **Severe downtime (>24 hours)**: -1.0 per incident
- **Pattern of unavailability**: -2.0 additional penalty

#### Malicious Behavior (-1.0 to -5.0)

- **Spamming**: -1.0 per incident
- **Data poisoning**: -2.0 per incident
- **Sybil attacks**: -3.0 per detected attack
- **Network disruption**: -5.0 per severe disruption

#### Policy Violations (-2.0 to -10.0)

- **Minor violations**: -2.0 per violation
- **Moderate violations**: -5.0 per violation
- **Severe violations**: -10.0 per violation
- **Illegal activities**: Immediate ban (score = 0)

## Trust Verification

### Reputation Token Generation

```php
function generateReputationToken(ReputationScore $reputation): string
{
    $tokenData = [
        'score' => $reputation->score,
        'timestamp' => now()->timestamp,
        'user_activity' => $reputation->successfulTasks + $reputation->failedTasks,
        'server_signature' => generateServerSignature()
    ];

    return hash('sha256', json_encode($tokenData));
}
```

### Token Validation

**Validation Steps:**

1. Verify token structure and required fields
2. Check timestamp (reject tokens older than 1 hour)
3. Validate server signature
4. Confirm reputation score matches current state
5. Verify user activity consistency

### Trust Proof Generation

```php
function generateTrustProof(Peer $peer1, Peer $peer2): TrustProof
{
    $proof = new TrustProof();
    $proof->peer1_id = $peer1->id;
    $proof->peer2_id = $peer2->id;
    $proof->reputation1 = $peer1->reputation->score;
    $proof->reputation2 = $peer2->reputation->score;
    $proof->timestamp = now()->timestamp;
    $proof->signature = signTrustProof($proof);

    return $proof;
}
```

## Reputation Propagation

### Gossip-Based Updates

**Update Message Format:**

```json
{
  "type": "reputation_update",
  "from_peer_id": "peer_uuid",
  "target_peer_id": "target_uuid",
  "timestamp": 1716240000,
  "reputation_change": 0.5,
  "reason": "successful_resource_sharing",
  "witness_peers": ["witness_1", "witness_2"],
  "signature": "cryptographic_signature"
}
```

### Propagation Rules

1. **Witness Requirement**: Minimum 2 witness peers for significant changes
2. **Threshold Validation**: Changes >1.0 require additional verification
3. **Decay Application**: Time-based decay applied before propagation
4. **Conflict Resolution**: Use weighted average for conflicting updates
5. **Rate Limiting**: Maximum 10 updates per peer per hour

### Conflict Resolution

**When multiple peers report different reputation scores:**

```php
function resolveReputationConflict(array $reports): float
{
    $weightedSum = 0;
    $totalWeight = 0;

    foreach ($reports as $report) {
        $weight = $report->reporter_reputation;
        $weightedSum += $report->reported_score * $weight;
        $totalWeight += $weight;
    }

    return $weightedSum / $totalWeight;
}
```

## Time-Based Decay

### Decay Mechanism

**Purpose:** Prevent reputation stagnation and encourage ongoing participation

**Decay Rate:** 0.5 points per day of inactivity

**Calculation:**

```
Decay Penalty = (Days Inactive × 0.5) × (Current Score / 100)
```

**Minimum Score Protection:** Score cannot decay below 5.0 for established users

**Recovery:** Active participation restores decayed reputation at 2× rate

### Activity Thresholds

**Active Status:** At least one successful interaction per 7 days
**Dormant Status:** No interactions for 7-30 days
**Inactive Status:** No interactions for 30+ days

**Status Effects:**

- **Active**: Normal reputation calculation
- **Dormant**: Decay applied, reduced network priority
- **Inactive**: Accelerated decay, limited network access

## Server-Level Reputation

### Server Reputation Calculation

```php
function calculateServerReputation(ServerNode $server): ReputationScore
{
    $userReputations = getUserReputations($server);

    $uptimeScore = calculateUptimeScore($server);        // Weight: 0.30
    $reliabilityScore = calculateReliabilityScore($server); // Weight: 0.25
    $userSatisfactionScore = calculateUserSatisfaction($server); // Weight: 0.25
    $networkHealthScore = calculateNetworkHealth($server); // Weight: 0.20

    $baseScore = $userReputations->average();

    return new ReputationScore(
        baseScore: $baseScore,
        uptimeWeight: 0.30,
        reliabilityWeight: 0.25,
        satisfactionWeight: 0.25,
        networkHealthWeight: 0.20
    );
}
```

### Server Trust Relationships

**Trust Establishment:**

1. Servers exchange reputation data
2. Verify cryptographic proofs
3. Establish trust relationship if both meet thresholds
4. Broadcast trust relationship to network

**Trust Levels:**

- **Direct Trust**: Direct peer relationship
- **Transitive Trust**: Through trusted intermediaries
- **Reputation-Based**: Based on aggregated reputation data

## Access Control

### Permission Matrix

| Reputation Range | Resource Sharing | P2P Communication | Digital Commons | Administrative |
| ---------------- | ---------------- | ----------------- | --------------- | -------------- |
| 0.0 - 4.9        | Read-only        | Disabled          | View-only       | None           |
| 5.0 - 9.9        | Limited          | Restricted        | Limited         | None           |
| 10.0 - 24.9      | Full             | Full              | Full            | None           |
| 25.0 - 49.9      | Priority         | Priority          | Priority        | Basic          |
| 50.0 - 74.9      | Elite            | Elite             | Elite           | Advanced       |
| 75.0 - 100.0     | Supreme          | Supreme           | Supreme         | Full           |

### Dynamic Permission Adjustment

**Real-time Permission Updates:**

- Permissions recalculated on reputation change
- Graceful degradation for score drops
- Immediate restoration for score recovery
- Audit logging for all permission changes

## Security Considerations

### Anti-Gaming Measures

**Prevention Strategies:**

- Rate limiting on reputation-affecting actions
- Minimum time between reputation updates
- Witness requirements for significant changes
- Pattern detection for reputation farming
- Statistical analysis for anomalous behavior

**Sybil Attack Prevention:**

- Device fingerprinting
- IP-based reputation correlation
- Behavioral pattern analysis
- Resource consumption monitoring
- Cross-validation across network

### Privacy Protection

**Data Minimization:**

- Store only necessary reputation data
- Anonymize reputation history after 90 days
- Aggregate statistics for public display
- Individual reputation visible only to owner

**Consent Management:**

- Explicit consent for reputation sharing
- Granular privacy controls
- Right to reputation data deletion
- Transparency in data usage

## Monitoring and Analytics

### Key Metrics

**Reputation Distribution:**

- Average reputation score across network
- Median reputation score
- Reputation score percentiles
- Active vs inactive user ratios

**Trust Network Health:**

- Trust relationship density
- Average trust path length
- Network clustering coefficient
- Trust propagation efficiency

**System Performance:**

- Reputation calculation latency
- Trust verification success rate
- Permission adjustment frequency
- Decay mechanism effectiveness

### Alerting

**Critical Alerts:**

- Reputation score manipulation detected
- Sybil attack patterns identified
- Trust verification failures spike
- System-wide reputation anomalies

**Warning Alerts:**

- Unusual reputation decay patterns
- High rate of permission downgrades
- Trust relationship failures
- Network partitioning events

## Implementation Notes

### Database Schema

**Users Table:**

```sql
CREATE TABLE users (
    id UUID PRIMARY KEY,
    reputation_score DECIMAL(5,2) DEFAULT 10.0,
    successful_tasks INT DEFAULT 0,
    failed_tasks INT DEFAULT 0,
    uptime_percentage DECIMAL(5,2) DEFAULT 100.0,
    user_satisfaction DECIMAL(3,2) DEFAULT 5.0,
    network_contributions INT DEFAULT 0,
    last_activity TIMESTAMP,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);
```

**Reputation History Table:**

```sql
CREATE TABLE reputation_history (
    id UUID PRIMARY KEY,
    user_id UUID REFERENCES users(id),
    score_change DECIMAL(5,2),
    previous_score DECIMAL(5,2),
    new_score DECIMAL(5,2),
    reason VARCHAR(255),
    changed_by UUID,
    timestamp TIMESTAMP,
    metadata JSONB
);
```

**Trust Relationships Table:**

```sql
CREATE TABLE trust_relationships (
    id UUID PRIMARY KEY,
    peer1_id UUID REFERENCES users(id),
    peer2_id UUID REFERENCES users(id),
    trust_level DECIMAL(5,2),
    established_at TIMESTAMP,
    last_verified TIMESTAMP,
    signature VARCHAR(255),
    status VARCHAR(50)
);
```

### API Endpoints

**Reputation Management:**

- `GET /api/reputation/{userId}`: Get user reputation
- `POST /api/reputation/{userId}/update`: Update reputation (admin)
- `GET /api/reputation/{userId}/history`: Get reputation history
- `POST /api/reputation/verify`: Verify reputation token

**Trust Management:**

- `POST /api/trust/establish`: Establish trust relationship
- `GET /api/trust/relationships`: Get trust relationships
- `POST /api/trust/verify`: Verify trust proof
- `DELETE /api/trust/{relationshipId}`: Remove trust relationship

## Future Enhancements

### Planned Improvements

1. **Machine Learning**: AI-based reputation scoring
2. **Contextual Trust**: Different reputation scores for different contexts
3. **Recovery Mechanisms**: Structured reputation recovery paths
4. **Cross-Network Trust**: Federation with external trust systems
5. **Quantum Resistance**: Post-quantum cryptographic proofs

### Research Areas

1. **Behavioral Economics**: Optimal incentive structures
2. **Network Theory**: Trust propagation optimization
3. **Game Theory**: Strategic behavior analysis
4. **Psychology**: User motivation and trust perception
5. **Sociology**: Community trust dynamics

---

**Document Version**: 1.0  
**Last Updated**: May 20, 2026  
**Trust System Version**: 1.0  
**For Atomaton Web OS Version**: 1.0
