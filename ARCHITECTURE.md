# ARCHITECTURE.md

> Target architecture for `api-v1`: a **modular monolith with a service layer**.
> Migration steps are in [PLAN.md](PLAN.md). Domain background is in
> [ERP_ARCHITECTURE_PLAN.md](ERP_ARCHITECTURE_PLAN.md) and
> [BILLING_LIFECYCLE.md](BILLING_LIFECYCLE.md).

## 1. Context

| Item | Value |
|---|---|
| Framework | Laravel 12, PHP 8.2 (`ext-bcmath`) |
| Consumer | `app-front` (Next.js 15), JSON over HTTPS with a Bearer token (`auth:api`) |
| Persistence | MySQL in production (SQLite locally/tests) |
| Async | Laravel queue (`database` driver) |
| External systems | Facturapi (PAC), SMTP, private file storage, Have I Been Pwned |
| Tests | Pest 3 (on PHPUnit) — feature + unit |

Why a modular monolith and not microservices: one team, one database, and strong
transactional needs between sales, invoices and payments. Billing/PAC is the only
part that might later be extracted; it already sits behind the `PacProvider`
contract, which keeps that option open.

## 2. Modules

| Module | Responsibility | Main entry points |
|---|---|---|
| **Identity** | Login, users, roles, password policy and recovery, session revocation | `AuthController`, `UserController`, `UserSecurityController`, `Services/Users`, `Services/Security` |
| **Company** | Tenant fiscal data, CSD, logo, email settings, Facturapi organization | `Company*Controller`, `Services/Company` |
| **Catalogs** | Clients, products (with taxes), employees | `ClientController`, `ProductController`, `EmployeController` |
| **Sales** | Quotes, sales, workflows, quote → sale → invoice conversion | `QuoteController`, `SaleController`, `Services/Sales` |
| **Billing** | Invoices, PAC issuance/cancellation, reconciliation, artifacts, email, health | `Invoice*Controller`, `Services/Billing`, `Infrastructure/Billing` |
| **Payments** | Payment registration, balances, REP (payment receipt CFDI) issue/cancel | `PaymentController`, `Services/Payments` |

**Shared kernel** (used by every module, owns no HTTP endpoints of its own except catalogs):

| Component | Contents |
|---|---|
| Tenancy | `CurrentTenant`, `TenantMiddleware`, `BelongsToCompany`, `CompanyScope` |
| Taxes | `LineTaxCalculator`, `TaxRuleValidator`, `LineTaxWriter`, `DecimalMath`, `LegalTaxRules` |
| SAT | `SatCatalog`, `SatFiscalValidator`, `CsdCertificateReader` |
| Audit | `AuditLogger`, `AuditLog` |

## 3. Layers

Every module follows the same four layers. Dependencies point **downward only**.

```
HTTP            Controller · FormRequest · Resource · Policy
  ↓
Application     Action (one per use case) · Orchestrator · DTO
  ↓
Domain          Models · Enums · Workflows · Calculators · Rules · Events · Exceptions
  ↓
Infrastructure  PAC adapters · Query objects · Storage · Mail · external HTTP
```

Target folder layout per module (PSR-4 `App\` → `app/` stays as is):

```
app/Modules/Billing/
├── Http/            Controllers, Requests, Resources, routes.php
├── Application/     Actions, Orchestrators, Data (DTOs)
├── Domain/          Models, Enums, Workflow, Rules, Events, Exceptions
├── Infrastructure/  Facturapi, Queries, Jobs, Listeners
├── Contracts/       Interfaces other modules may depend on
└── BillingServiceProvider.php
```

## 4. Services Architecture Diagram

```mermaid
flowchart TB
    FE["app-front<br/>Next.js 15"] -->|"HTTPS JSON + Bearer token"| MW
    CLI["Artisan commands<br/>backfills · health · PAC tools"] --> APP

    subgraph HTTP["HTTP layer"]
        MW["Middleware<br/>auth:api · active · password.current<br/>throttle · TenantMiddleware"]
        CTRL["Thin controllers<br/>FormRequest → Action → Resource"]
        POL["Policies"]
        MW --> CTRL
        CTRL -.->|authorize| POL
    end

    subgraph APP["Application layer · modules"]
        ID["Identity<br/>Auth · Users · Password recovery · Security"]
        CO["Company<br/>Fiscal data · CSD · Logo · Email settings"]
        CAT["Catalogs<br/>Clients · Products · Employees"]
        SAL["Sales<br/>Quotes · Sales · Workflows · Converters"]
        BIL["Billing<br/>Issue · Cancel · Reconcile · Artifacts · Email · Health"]
        PAY["Payments<br/>Register · Balance · REP issue · REP cancel"]
    end

    subgraph DOM["Domain · shared kernel"]
        TAX["Taxes<br/>LineTaxCalculator · TaxRuleValidator · DecimalMath"]
        SAT["SAT<br/>Catalogs · Fiscal validator · CSD reader"]
        TEN["Tenancy<br/>CurrentTenant · CompanyScope"]
        AUD["Audit<br/>AuditLogger"]
        EVT["Domain events<br/>InvoiceIssued"]
    end

    subgraph INFRA["Infrastructure"]
        PAC["PacProvider contract<br/>FacturapiProvider adapter"]
        ORG["FacturapiOrganizationClient"]
        QRY["Eloquent models + Query objects"]
        JOBS["Queued jobs<br/>DownloadInvoiceArtifacts · SendInvoiceEmail"]
    end

    subgraph EXT["External systems"]
        FAPI[("Facturapi PAC API")]
        DB[("MySQL")]
        Q[("Queue · database")]
        FS[("Private storage<br/>XML · PDF · logos")]
        SMTP["SMTP"]
        HIBP["Have I Been Pwned"]
    end

    CTRL --> ID & CO & CAT & SAL & BIL & PAY
    SAL -->|"InvoicingGateway contract"| BIL
    PAY -->|"InvoiceBalance · contract"| BIL
    CAT & SAL & BIL & PAY --> TAX
    CAT & CO & BIL --> SAT
    ID & CO & BIL & PAY -.-> AUD
    BIL & PAY --> PAC --> FAPI
    CO --> ORG --> FAPI
    CO --> FS
    BIL --> EVT -->|listeners| JOBS
    JOBS --> Q
    JOBS --> FS
    JOBS --> SMTP
    ID --> SMTP
    ID --> HIBP
    APP --> QRY --> DB
    TEN -.->|global scope| QRY
```

## 5. Invoice issuance flow

```mermaid
sequenceDiagram
    actor U as User
    participant C as InvoiceBusinessActionController
    participant O as OrchestrateInvoiceIssuanceService
    participant I as IssueInvoiceToPacService
    participant S as StampPacDraftInvoiceService
    participant R as PacProviderResolver
    participant P as FacturapiProvider
    participant L as InvoiceIssued listeners
    participant J as Queued jobs

    U->>C: POST /invoices/{id}/operations/issue
    C->>C: Policy + throttle:pac-actions
    C->>O: issue(invoice)
    O->>O: assertReady + InvoiceWorkflow (ready → issued)
    O->>I: issue(invoice, folioChecked, draftPrepared)
    I->>S: stamp prepared PAC draft
    S->>R: forInvoice(invoice)
    R-->>S: PacProvider (company organization)
    S->>P: stampDraftInvoice(externalId)
    P-->>S: PacInvoiceResult (UUID, folio)
    S-)L: event InvoiceIssued
    L-)J: DownloadInvoiceArtifactsJob · SendInvoiceEmailJob
    C-->>U: 200 InvoiceResource
```

## 6. Design patterns in use

Reference: <https://refactoring.guru/design-patterns>

| Pattern | Where |
|---|---|
| Adapter + Strategy | `PacProvider` contract, `FacturapiProvider` implementation |
| Factory Method | `PacProviderResolver::forCompany()` / `forInvoice()` |
| Facade | `Orchestrate*Service` — one entry point per business process |
| State | `SaleWorkflow`, `QuoteWorkflow`, `InvoiceWorkflow` |
| Command | Actions (target) and queued jobs |
| Observer | `InvoiceIssued` event and its listeners |
| Template Method | `HasCalculableItems` + calculators |
| Chain of Responsibility (target) | Readiness and guard checks before PAC calls |
| Proxy (target) | Cached `SatCatalog` lookups |

## 7. Architecture rules

Enforced with Pest `arch()` tests (see PLAN.md, Phase 0).

1. Controllers call Application code only: no `DB::`, `Model::create`, `Model::all()` or query building in controllers.
2. Modules talk through `Contracts/` interfaces or domain events — never through another module's concrete classes.
3. Only `Infrastructure` calls external HTTP APIs.
4. Every tenant-owned model uses `BelongsToCompany`; every tenant-owned endpoint has a Policy.
5. Every list endpoint is paginated or explicitly bounded.
6. Domain exceptions live in the module's `Domain/Exceptions`, not mixed with services.
7. Moving a Job, Event or Listener class requires draining the queue first (serialized payloads hold the class name).
