# PLAN.md

## Plan — Migration to a services architecture (modular monolith)

> Target design: [ARCHITECTURE.md](ARCHITECTURE.md).
> Baseline: `origin/master` at `e35e6c4` (FASE 6.35).
> Every phase keeps behaviour unchanged, keeps all tests green, and ships as its own
> branch from `staging` with a `CHANGELOG.md` entry.

---

## 1. Current state

### 1.1 What already works well

| Concern | Where | Pattern |
|---|---|---|
| PAC integration behind a contract | `app/Contracts/Billing/PacProvider.php`, `app/Infrastructure/Billing/Facturapi/*`, bound in `BillingServiceProvider` | Adapter + Strategy; Factory Method via `PacProviderResolver` |
| Invoice processes | `Services/Billing/Orchestrate*Service.php` | Facade |
| State machines | `SaleWorkflow`, `QuoteWorkflow`, `InvoiceWorkflow` | State |
| Async side effects | `InvoiceIssued` → 3 listeners → 2 queued jobs | Observer + Command |
| Layer DTOs | `app/Data/Billing/*` | DTO |
| Tenant isolation | `CurrentTenant`, `BelongsToCompany`, `CompanyScope`, 11 policies | Global scope |
| Line calculations | `HasCalculableItems`, `LineItemCalculator` | Template Method |
| Paginated lists | Sales, invoices, payments | — |

### 1.2 Problems to fix

| # | Problem | Location | Impact |
|---|---|---|---|
| P1 | Business logic in controllers (transactions, tax sync, filter building, folio generation, direct Eloquent writes) | `ProductController` (`store`/`update`/`syncTaxes`), `SaleController` (`index`/`store`), `InvoiceController::update`, `ClientController`, `EmployeController`, `UserController` | Medium — logic can't be reused from commands/jobs, harder to test |
| P2 | Unbounded lists | `ClientController.php:17` `Client::all()`, `EmployeController.php:17` `Employe::all()`, `ProductController.php:28` `Product::all()`, `QuoteController.php:31` `Quote::with('items')->latest()->get()` | **High** — O(n) time and memory per request, grows with each company's data |
| P3 | Code grouped by technical layer; Billing spread across 7 top-level folders; domain rules in `Support/Billing` (`SalePaymentRules`, `PacTotalTolerance`, `CancellationReceiverDeadline`) | `app/Services`, `app/Support`, `app/Data`, `app/Contracts`, `app/Infrastructure`, `app/Exceptions`, `app/Events`… | Medium — hard to see module boundaries |
| P4 | Modules depend on each other's concrete classes | `SaleController` → `Billing\SaleBillingReadinessService`, `InvoiceResource`; Payments → Billing services | Medium — any change in Billing ripples outward |
| P5 | Oversized services | `DownloadCancellationReceiptService` (629 lines), `ReconcileInvoiceWithPacService` (563), `DownloadInvoiceArtifactsService` (559), `SaleBillingReadinessService` (478), `CancelInvoiceWithPacService` (454), `StampPacDraftInvoiceService` (438) | Medium — hard to test and review |
| P6 | Fat `PacProvider` interface (invoices, drafts, payments, cancellation, email, downloads) | `app/Contracts/Billing/PacProvider.php` | Low/Medium — a second PAC must implement everything |
| P7 | Static access to SAT catalogs | `SatCatalog::existingProductKeys()` etc. | Low — can't mock or cache |
| P8 | Inconsistent exception placement | `app/Exceptions/*` vs `app/Services/Payments/*Exception.php` | Low |
| P9 | Leftovers | `LegacyInvoiceController` (no routes), legacy `/invoices/{id}/ready|issue|cancel`, 13 `FacturapiTest*` commands in production | Low |
| P10 | Hand-written routes in one 200+ line file | `routes/api.php` | Low |

---

## 2. Phases (AI-DLC: Inception → Construction → Operations)

### Phase 0 — Inception / baseline
Branch: `feature/architecture-baseline`

1. Add `ARCHITECTURE.md` and `PLAN.md` (this branch).
2. Add `tests/Architecture/LayersTest.php` with Pest `arch()` rules from ARCHITECTURE.md §7. Start with an **allowlist** of current violations; each later phase removes entries.
   ```php
   arch('controllers do not touch the database directly')
       ->expect('App\Http\Controllers')
       ->not->toUse(['Illuminate\Support\Facades\DB'])
       ->ignoring([/* allowlist, shrinks every phase */]);
   ```
3. Record an ADR: `docs/adr/0001-modular-monolith.md`.
4. Run the full suite and record the baseline.

**Done when:** arch tests are green with the allowlist; the suite passes.

### Phase 1 — Catalogs: thin controllers and pagination (P1, P2)
Branch: `feature/catalogs-actions`

1. Create Actions: `CreateClientAction`, `UpdateClientAction`, `CreateProductAction`, `UpdateProductAction` (moves `syncTaxes` + transaction), `CreateEmployeAction`, `UpdateEmployeAction`.
2. Controllers become: authorize → `$action->handle($request->toData())` → Resource.
3. Paginate `clients`, `products`, `employees`, `quotes`.
   ⚠️ `app-front` expects plain arrays (`JsonResource::withoutWrapping()`). Make pagination **opt-in** (`?per_page=`) first; switch the default once the frontend is updated.
4. Unit test per Action; feature test per endpoint (including the opt-in pagination).

**Done when:** Catalogs controllers are removed from the arch allowlist.

### Phase 2 — Sales and Quotes (P1, P4)
Branch: `feature/sales-actions`

1. Query objects: `SaleIndexQuery`, `QuoteIndexQuery` (filters + eager loading).
2. Actions: `CreateSaleAction` (owns folio generation), `UpdateSaleAction`, `CreateQuoteAction`, `UpdateQuoteAction`.
3. Add `Billing\Contracts\InvoicingGateway` (readiness + invoice-from-sale). Sales depends on the contract, Billing implements it.
4. Tests for each Action, the Query objects and the gateway binding.

### Phase 3 — Billing and Payments consolidation (P3, P5, P6, P8, P9)
Branch: `feature/billing-consolidation`

1. Move domain rules from `Support/Billing` to `Billing/Domain/Rules`.
2. Split the six services over 430 lines into steps (fetch → verify → store → audit). Use **Chain of Responsibility** for readiness and guard checks.
3. Split `PacProvider` by Interface Segregation: `PacInvoiceGateway`, `PacDraftGateway`, `PacPaymentGateway`, `PacArtifactGateway`, `PacCancellationGateway`. `FacturapiProvider` implements them all, so nothing breaks.
4. Move Payments exceptions to `Payments/Domain/Exceptions`.
5. Legacy invoice routes: return a `Deprecation` header, then remove them in a later release. Delete `LegacyInvoiceController`.
6. Register `FacturapiTest*` commands only outside production.

### Phase 4 — Module namespaces (P3, P10)
One branch per module: `feature/module-<name>`

1. Move code into `app/Modules/<Module>/{Http,Application,Domain,Infrastructure,Contracts}` in this order: Catalogs → Identity → Company → Sales → Payments → Billing (lowest to highest risk).
2. One ServiceProvider and one `routes.php` per module, loaded from `bootstrap/app.php`; use `Route::apiResource` where it fits.
3. ⚠️ **Drain the queue before deploying any move of Jobs, Events or Listeners** — serialized jobs store the full class name.
4. Update policy registration in `AppServiceProvider` and all imports; run the suite after each module.

### Phase 5 — Operations: shared concerns and performance (P7)
Branch: `feature/shared-kernel`

1. Turn `SatCatalog` into an injectable `SatCatalogRepository` with a caching **Proxy** (`Cache::remember`, invalidated by `ImportSatCatalogs`).
2. Publish more domain events (`SaleConfirmed`, `InvoiceCancelled`, `PaymentIssued`) in place of direct cross-module calls.
3. Add indexes for the new paginated lists if missing (`company_id` + sort column).
4. Remove the arch-test allowlist completely.

---

## 3. Per-branch checklist

- [ ] `git fetch --all`, branch from `staging`
- [ ] Changes + unit/feature tests (Pest)
- [ ] `composer test` green, `composer lint:check` clean
- [ ] `CHANGELOG.md` entry
- [ ] Commit, push, PR into `staging`

## 4. Risks

| Risk | Mitigation |
|---|---|
| Breaking the `app-front` JSON contract | Opt-in pagination; resources unchanged; feature tests on response shape |
| Queued jobs failing after class moves | Drain the queue before deploying; move Jobs/Events/Listeners last within a module |
| Tenant data leaks during refactors | Keep `CompanyScope` + policies; tenant tests in `tests/Feature/Tenant` must stay green |
| Big-bang namespace move | One module per branch, lowest risk first |
