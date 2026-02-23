# Blockchain Gates (Laravel)

Ethereum Sepolia block indexer + withdrawal API. Part of a two-service architecture:

1. **Laravel Gates** (this repo) — database, block indexer, API, RPC broadcast
2. **Go Wallet Service** — HD address derivation, address validation, offline tx signing

## 1. Architecture

Per TZ section 1. System consists of:

1. Service "Gates" on Laravel (DB, indexer, API, RPC)
2. Go Wallet Service (HD, addresses, offline signing)

```
                        HTTP
  Laravel (this repo) ---------> Go Wallet Service
    |                               - HD address derivation
    |-- MySQL (gates, addresses,    - Address validation
    |   deposits, withdrawals)      - Offline tx signing
    |
    +-- RPC --> Ethereum Sepolia
         (indexing + broadcast)
```

- Network: Ethereum Sepolia (chain_id: 11155111)
- Database: MySQL / MariaDB (only in Laravel). Go service does not use a database.
- Laravel handles: database, block scanning, deposit detection, withdrawal flow, transaction broadcast
- Go Wallet Service handles: key derivation, address generation, offline signing. It never touches the blockchain directly.

## Requirements

- PHP 8.1+ with extensions: `bcmath`, `gmp`, `json`, `pdo_mysql` (or `pdo_sqlite` for local dev)
- Composer
- MySQL 8.0+ / MariaDB 10.6+ (production) or SQLite (local dev)
- Go Wallet Service running (see companion repo)
- Ethereum Sepolia RPC endpoint (Alchemy, Infura, or public) or Foundry `anvil` for local testing

## Setup

```bash
git clone <repo-url> && cd laravel-gates
composer install
cp .env.example .env
php artisan key:generate
```

Edit `.env`:

| Variable | Description | Example |
|---|---|---|
| `DB_*` | MySQL connection | standard Laravel |
| `ETH_SEPOLIA_RPC_URL` | Sepolia JSON-RPC endpoint | `https://eth-sepolia.g.alchemy.com/v2/YOUR_KEY` |
| `USDC_SEPOLIA_CONTRACT` | USDC token address on Sepolia | `0x1c7D4B196Cb0C7B01d743Fbc6116a902379C7238` |
| `GO_WALLET_URL` | Go Wallet Service base URL | `http://127.0.0.1:8000` |

Run migrations and seed gates:

```bash
php artisan migrate --seed
```

This creates the `gates` table with two rows (per TZ section 2):
- `eth_sepolia` (NATIVE, ETH)
- `usdc_sepolia` (ERC20, USDC, parent = eth_sepolia)

## 2. Gates (per TZ section 2)

Table `gates` with two rows. Fields per TZ:

| Field | Type | Description |
|---|---|---|
| `id` | bigint PK | Auto-increment |
| `name` | string, unique | Gate identifier (`eth_sepolia`, `usdc_sepolia`) |
| `rpc_url` | string, nullable | JSON-RPC endpoint (set on BASE gate only) |
| `chain_id` | int | 11155111 (Sepolia) |
| `confirmations_required` | int | 12 |
| `parent_gate_id` | FK -> gates, nullable | `null` for BASE, `1` for ERC-20 |
| `asset_type` | enum | `NATIVE` or `ERC20` |
| `token_contract` | string, nullable | ERC-20 contract address |

Additional implementation fields: `token_decimals` (18 for ETH, 6 for USDC), `wallet_gate_name` (Go service gate name: `ethereum`).

Two rows per TZ:

| name | asset_type | chain_id | confirmations_required | parent_gate_id |
|---|---|---|---|---|
| `eth_sepolia` | NATIVE | 11155111 | 12 | null |
| `usdc_sepolia` | ERC20 | 11155111 | 12 | 1 |

### 2.1 BASE gate

Per TZ section 2.1:
- Addresses are created for the **BASE gate** (eth_sepolia)
- Deposits and withdrawals are created for the **ASSET gate** (eth_sepolia or usdc_sepolia)

### Addresses (per TZ section 2.1)

Table `addresses`. Fields:

| Field | Type | Description |
|---|---|---|
| `id` | bigint PK | Auto-increment |
| `gate_id` | FK -> gates | BASE gate (NATIVE) |
| `account` | int | HD path component |
| `change` | int | HD path component |
| `address_index` | int | HD path component |
| `address` | string(42), unique | Ethereum address |

Addresses are obtained via Go `/api/v1/createaddress` (per TZ).

Unique constraint: `(gate_id, account, change, address_index)`.

### Deposits (per TZ section 2.2)

Table `deposits`. Fields:

| Field | Type | Description |
|---|---|---|
| `id` | bigint PK | Auto-increment |
| `asset_gate_id` | FK -> gates | ASSET gate (NATIVE or ERC-20) |
| `address_id` | FK -> addresses | Receiving deposit address |
| `tx_hash` | string(66) | Transaction hash |
| `log_index` | int | `0` for ETH native, actual log index for ERC-20 |
| `amount_base_units` | string | Amount in wei (stored as string, no float) |
| `block_number` | bigint | Block number where tx was mined |
| `block_hash` | string(66) | Block hash (for reorg detection per TZ section 2.3) |
| `from_address` | string(42), nullable | Sender address |
| `status` | string | Default `CONFIRMED` |

Uniqueness per TZ: `(asset_gate_id, tx_hash, log_index)` — composite unique index.

### Withdrawals (per TZ section 2.4)

Table `withdrawals`. Fields:

| Field | Type | Description |
|---|---|---|
| `id` | bigint PK | Auto-increment |
| `asset_gate_id` | FK -> gates | Target ASSET gate |
| `to_address` | string(42) | Recipient address |
| `amount` | string | Human-readable amount (as received in API request) |
| `amount_base_units` | string | Amount in wei / smallest unit |
| `status` | enum | `CREATED`, `BROADCASTED`, `CONFIRMED`, `FAILED` |
| `tx_hash` | string, nullable | Set after broadcast |
| `signed_tx` | text, nullable | RLP-encoded signed transaction |
| `block_number` | bigint, nullable | Set on CONFIRMED/FAILED |
| `block_hash` | string, nullable | Set on CONFIRMED/FAILED |
| `error_message` | text, nullable | Set on FAILED |

### Indexer states (per TZ section 2.3)

Table `indexer_states`. Tracks indexer progress. Stores `last_block_hash` for reorg detection.

| Field | Type | Description |
|---|---|---|
| `id` | bigint PK | Auto-increment |
| `base_gate_id` | FK -> gates, unique | One row per BASE gate |
| `last_scanned_block` | bigint | Last successfully indexed block |
| `last_block_hash` | string, nullable | Hash of last indexed block |

## API

### POST /api/addresses

Create a deposit address for the BASE gate. Address is derived via Go `/api/v1/createaddress` and stored for indexing.

```bash
curl -X POST http://127.0.0.1:8001/api/addresses \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "base_gate": "eth_sepolia",
    "account": 0,
    "change": 0,
    "address_index": 15
  }'
```

Response (201):

```json
{
  "id": 1,
  "gate": "eth_sepolia",
  "account": 0,
  "change": 0,
  "address_index": 15,
  "address": "0x..."
}
```

Only BASE (NATIVE) gates are accepted. If the address already exists, returns existing record (200).

### POST /api/withdrawals (per TZ section 2.4)

Request per TZ:

```json
{
  "asset_gate": "usdc_sepolia",
  "to_address": "0xRecipient",
  "amount": "100"
}
```

or

```json
{
  "asset_gate": "eth_sepolia",
  "to_address": "0xRecipient",
  "amount": "0.0004"
}
```

Rules per TZ: `amount` is a **string**, float is **not used**.

**ETH example:**

```bash
curl -X POST http://127.0.0.1:8001/api/withdrawals \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "asset_gate": "eth_sepolia",
    "to_address": "0x70997970C51812dc3A010C7d01b50e0d17dc79C8",
    "amount": "0.001"
  }'
```

**USDC example:**

```bash
curl -X POST http://127.0.0.1:8001/api/withdrawals \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "asset_gate": "usdc_sepolia",
    "to_address": "0x70997970C51812dc3A010C7d01b50e0d17dc79C8",
    "amount": "10"
  }'
```

**Flow (per TZ section 2.4):**

1. Validate `to_address` via Go `/api/v1/validateaddress`
2. Determine decimals: ETH -> 18, ERC-20 -> `token_decimals`
3. Convert `amount` to base units via `bcmath`/`gmp` (no floats)
4. Create withdrawal with status `CREATED`
5. Build tx params for Go `/api/v1/tx`:
   - **ETH**: `to` = to_address, `value_wei` = amount_base_units, `data` = `"0x"`
   - **ERC-20**: `to` = token_contract, `value_wei` = `"0"`, `data` = calldata `transfer(to_address, amount_base_units)`
6. Call Go `/api/v1/tx` -> receive `signed_tx` + `tx_hash`
7. Broadcast `signed_tx` via `eth_sendRawTransaction` through BASE gate `rpc_url` (per TZ: `asset_gate.parent_gate.rpc_url`)
8. Save `signed_tx`, `tx_hash`, update status -> `BROADCASTED`

Response per TZ:

```json
{
  "id": 1,
  "asset_gate": "usdc_sepolia",
  "amount": "100",
  "amount_base_units": "100000000",
  "status": "BROADCASTED",
  "tx_hash": "0x..."
}
```

## Indexer (per TZ section 2.2)

Command per TZ:

```bash
php artisan blockchain:index --base_gate=eth_sepolia
```

> **Note:** TZ references `--base_gate=ethereum_sepolia` in the command example, but the actual gate name in the database is `eth_sepolia`. Use `eth_sepolia`.

**Logic per TZ:**
1. Get `last_scanned_block` from previous run
2. Get `latest` block from RPC
3. Scan blocks from `last_scanned_block + 1` to `latest - confirmations_required` (only confirmed blocks)
4. For each block: save `block_number` + `block_hash`, verify `parentHash`

**First run** initializes indexer state at the current confirmed block. **Second run** starts scanning.

### ETH (NATIVE asset gate) per TZ

- `tx.to` = our address
- Create deposit in ASSET gate with `asset_type=NATIVE`
- `log_index = 0` (no log for ETH native)

### ERC-20 per TZ

- `eth_getLogs` by `token_contract`
- Check `Transfer(address,address,uint256)` events
- Account for `log_index`
- Filter events where `to` = our address
- Create deposit in corresponding ASSET gate

### Uniqueness per TZ

`(asset_gate_id, tx_hash, log_index)` — composite unique index prevents duplicates on rescan.

Scheduled via `routes/console.php`:

```bash
* * * * * php /path/to/artisan blockchain:index --base_gate=eth_sepolia
```

## Reorg strategy (per TZ section 2.3)

Per TZ: store `block_hash`, verify `parent_hash`, describe rollback strategy in README.

**Detection:**
Each scanned block's `hash` is stored. When scanning the next block, `parentHash` is compared against the stored hash of the previous block. A mismatch means the chain has reorganized.

**Handling:**
1. On `parentHash` mismatch at block N:
   - Roll back 20 blocks: set target = N - 1 - 20
   - Delete all deposits (ETH + ERC-20) with `block_number > target` (target is the last trusted block; deposits at that block are preserved)
   - Reset `last_scanned_block` to the rollback target
   - Exit with failure code
2. Next run rescans the rolled-back range from scratch

**Why this is sufficient for the prototype:**
- Only blocks with 12+ confirmations are indexed, so reorgs at that depth are extremely rare on Ethereum
- The 20-block rollback depth exceeds any realistic reorg scenario
- Deposits are re-created idempotently on rescan (unique index on `asset_gate_id, tx_hash, log_index`)

**Production improvements** (not implemented):
- Store full block hash chain in a `scanned_blocks` table for precise rollback
- Mark rolled-back deposits as `REVERTED` instead of deleting
- Alert/webhook on reorg detection

## Withdrawal status sync

After broadcasting, withdrawals stay in `BROADCASTED` status until confirmed on-chain:

```bash
php artisan withdrawals:sync-status
php artisan withdrawals:sync-status --limit=50
```

Checks `eth_getTransactionReceipt` for each `BROADCASTED` withdrawal:
- receipt `status == 0x1` AND `latestBlock - txBlock >= confirmations_required` -> `CONFIRMED` (with `block_number`/`block_hash` saved)
- receipt `status == 0x1` but insufficient confirmations -> stays `BROADCASTED` (retried next run)
- receipt `status == 0x0` -> `FAILED` (reverted, with `block_number`/`block_hash`/`error_message` saved)
- receipt is `null` -> still pending, skip

Scheduled every minute via `routes/console.php`.

## Amount handling

Per TZ: `amount` is a string, float is **not used**.

All monetary amounts are handled as **strings** using `bcmath`/`gmp`:
- ETH: 18 decimals. `"0.001"` -> `"1000000000000000"` wei
- USDC: 6 decimals. `"10"` -> `"10000000"` base units
- Hex values from RPC are converted via `gmp_init($hex, 16)` -> `gmp_strval(..., 10)`

## Project structure

```
app/
├── Console/Commands/
│   ├── BlockchainIndex.php        # artisan blockchain:index
│   └── WithdrawalsSyncStatus.php  # artisan withdrawals:sync-status
├── Enums/
│   ├── GateAssetType.php          # NATIVE | ERC20
│   └── WithdrawalStatus.php       # CREATED | BROADCASTED | CONFIRMED | FAILED
├── Exceptions/
│   ├── InvalidAddressException.php
│   ├── RpcException.php
│   └── WalletServiceException.php
├── Http/
│   ├── Controllers/
│   │   ├── AddressController.php     # POST /api/addresses
│   │   └── WithdrawalController.php  # POST /api/withdrawals
│   └── Requests/
│       ├── AddressRequest.php
│       └── WithdrawalRequest.php
├── Models/
│   ├── Gate.php                   # self-referential parent/children
│   ├── Address.php
│   ├── Deposit.php
│   ├── Withdrawal.php
│   └── IndexerState.php
└── Services/
    ├── EthRpcClient.php           # JSON-RPC client (eth_*)
    ├── EthRpcClientFactory.php    # DI factory for RPC client
    └── WalletClient.php           # HTTP client to Go service
config/
└── blockchain.php                 # Blockchain env settings
database/
├── migrations/                    # MySQL/MariaDB migrations
└── seeders/
    └── GateSeeder.php             # Seeds eth_sepolia + usdc_sepolia
```

## Tests

```bash
php artisan test
```

## Production notes

- **Database**: `DB_CONNECTION=mysql` (or `mariadb`) per TZ. Migrations are MySQL-compatible. SQLite is for local dev only.
- **Cache driver**: `CACHE_STORE=redis` recommended for reliable nonce locking under concurrent withdrawals.
- **Scheduler**: `php artisan schedule:work` or crontab (`* * * * * cd /path && php artisan schedule:run >> /dev/null 2>&1`) for periodic indexing, status sync, and stale withdrawal cleanup.
- **Ports**: Go Wallet Service on 8000. Laravel on 8001: `php artisan serve --port=8001`.

---

## Local development (Quickstart)

Full local setup on **Windows** with a local Ethereum chain.

### Prerequisites

| Tool | Install |
|---|---|
| PHP 8.1+ | `scoop install php` or [windows.php.net](https://windows.php.net/download/) |
| Composer | `scoop install composer` or [getcomposer.org](https://getcomposer.org/) |
| Go 1.22+ | `scoop install go` or [go.dev](https://go.dev/dl/) |
| Foundry (anvil) | `curl -L https://foundry.paradigm.xyz \| bash` then `foundryup` |
| SQLite | Bundled with PHP (`pdo_sqlite` extension) |

### 1. Start anvil (local Ethereum)

```powershell
# Terminal 1
anvil --chain-id 31337
```

Anvil starts on `http://127.0.0.1:8545` with 10 pre-funded accounts (10000 ETH each).
Account #0 (`0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266`) matches HD mnemonic `test test test test test test test test test test test junk` at path `m/44'/60'/0'/0/0`.

### 2. Start Go Wallet Service

```powershell
# Terminal 2
cd Gorepo
go build -tags purego -o go-wallet-service.exe .
.\go-wallet-service.exe
```

Verify:

```powershell
curl.exe -s -X POST http://127.0.0.1:8000/api/v1/createaddress `
  -H "Content-Type: application/json" `
  -d '{\"gate\":\"ethereum\",\"account\":0,\"change\":0,\"address_index\":0}'
```

Expected: `{"address":"0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266"}`

### 3. Setup Laravel

```powershell
# Terminal 3
cd Lavarelrepo
composer install
cp .env.example .env
php artisan key:generate
```

Edit `.env` for local dev with SQLite:

```
DB_CONNECTION=sqlite
# DB_HOST=...        (comment out MySQL lines)
# DB_DATABASE=...
```

Create SQLite file and run migrations:

```powershell
New-Item -Path database/database.sqlite -ItemType File -Force
php artisan migrate --seed
```

### 4. Update gate for local anvil

Override `rpc_url` and `chain_id` for local anvil:

```powershell
php artisan tinker --execute="App\Models\Gate::where('name','eth_sepolia')->update(['rpc_url'=>'http://127.0.0.1:8545','chain_id'=>31337]);"
```

### 5. Start Laravel dev server

```powershell
php artisan serve --port=8001
```

Laravel API is now on `http://127.0.0.1:8001`.

### 6. Create a withdrawal (end-to-end)

```powershell
curl.exe -s -X POST http://127.0.0.1:8001/api/withdrawals `
  -H "Content-Type: application/json" `
  -H "Accept: application/json" `
  -d '{\"asset_gate\":\"eth_sepolia\",\"to_address\":\"0x70997970C51812dc3A010C7d01b50e0d17dc79C8\",\"amount\":\"0.000001\"}'
```

Expected (HTTP 201):

```json
{
  "id": 1,
  "asset_gate": "eth_sepolia",
  "amount": "0.000001",
  "amount_base_units": "1000000000000",
  "status": "BROADCASTED",
  "tx_hash": "0x..."
}
```

### 7. Smoke test: full confirmation flow

```powershell
# 1) Create withdrawal
Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8001/api/withdrawals" `
  -ContentType "application/json" `
  -Headers @{ Accept="application/json" } `
  -Body '{"asset_gate":"eth_sepolia","to_address":"0x70997970C51812dc3A010C7d01b50e0d17dc79C8","amount":"0.000001"}'

# 2) Mine blocks to satisfy confirmations_required (12)
curl.exe -s -X POST http://127.0.0.1:8545 `
  -H "Content-Type: application/json" `
  -d '{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"anvil_mine\",\"params\":[\"0x20\"]}'

# 3) Sync on-chain confirmations -> CONFIRMED
php artisan withdrawals:sync-status

# 4) Verify status + traceability fields
php artisan tinker --execute="echo App\Models\Withdrawal::latest('id')->first()->status->value;"
php artisan tinker --execute="echo App\Models\Withdrawal::latest('id')->first()->block_number;"
php artisan tinker --execute="echo App\Models\Withdrawal::latest('id')->first()->block_hash;"
```

Expected results:
- Step 1: HTTP 201 with `status: "BROADCASTED"` and `tx_hash`
- Step 3: `[1] 0x... -> CONFIRMED`
- Step 4: status = `CONFIRMED`, `block_number` and `block_hash` are non-null

### Smoke test summary

| Step | Command | Expected |
|---|---|---|
| Go service health | `curl POST /api/v1/createaddress` | `{"address":"0xf39F..."}` |
| Create withdrawal | `POST /api/withdrawals` | 201, status=`BROADCASTED`, tx_hash present |
| Mine blocks | `anvil_mine 0x20` | 32 blocks mined |
| Sync status | `php artisan withdrawals:sync-status` | `[1] 0x... -> CONFIRMED` |
| DB check: status | `Withdrawal::latest('id')->first()->status->value` | `CONFIRMED` |
| DB check: block_number | `Withdrawal::latest('id')->first()->block_number` | non-null integer |
| DB check: block_hash | `Withdrawal::latest('id')->first()->block_hash` | `0x...` (66 chars) |

---

## Troubleshooting

### `302 redirect` or HTML instead of JSON

Always include `Accept: application/json` header:

```powershell
# Correct
curl.exe -X POST http://127.0.0.1:8001/api/withdrawals -H "Content-Type: application/json" -H "Accept: application/json" -d "@body.json"
```

### `422 Unprocessable Entity`

Check that all fields are present and correctly typed:
- `asset_gate` must match a `name` in gates table exactly
- `amount` must be a string, not a number — `"0.001"` not `0.001`
- `to_address` must be `0x` + 40 hex chars

### `502 Bad Gateway` on withdrawal

Go Wallet Service or RPC node is unreachable. Check:
1. Is Go service running? Test with `/api/v1/validateaddress`
2. Is anvil/RPC running? Test with `eth_blockNumber`
3. Does the gate have correct `rpc_url`?

### `insufficient funds` or gas errors

The sending address `0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266` (HD path `m/44'/60'/0'/0/0`) must have ETH for gas. On anvil this is pre-funded. On Sepolia, use a faucet.

### `withdrawals:sync-status` shows 0 withdrawals

- Withdrawal must have status `BROADCASTED` and non-null `tx_hash`
- If already `CONFIRMED` or `FAILED`, the command skips it
