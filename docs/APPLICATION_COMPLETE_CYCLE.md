# Application Complete Cycle — Who Acts Next

**Scheme:** Regularization of Possession · Clause 3(ii) · Scheme 1977  
**One line:** *Applicant files → District Officer (Deputy Administrator) → Rent & arrears → Administrator approves → Agreement & order → Regularized.*

**Current deployment:** no separate Accounts Officer fee gate and no Dealing Assistant desk.

---

## Happy path (filing → regularized)

| # | Stage in system | Who entertains | What they do | Next officer |
|---|-----------------|----------------|--------------|--------------|
| 1 | **Basic OR full submit** | **Applicant** | Basic: step-1 particulars → *Requests to call*. Full: 6-step wizard + biometric + Rs. 5,000 → submit | **District Officer (Deputy Admin)** |
| 2 | **Call & complete** *(if basic)* | **District Officer** | Calls applicant; completes property / possession / evidence / fee; submits | **District Officer** |
| 3 | **Scrutiny** | **District Officer** | Check eligibility, documents, possession cut-off (before 1 Jan 2010) | DO continues *(or returns / rejects)* |
| 4 | **Site Inspection** | **District Officer** | Record site visit / findings | DO continues |
| 5 | **Assessment Proposed** | **District Officer** | Propose monthly rent (FBR / DC / comparables) — Clause 10 | DO continues |
| 6 | **Notice Issued → Objection Window** | **District Officer** | Issue notice; **15-day** objection window; **60-day** assessment clock | Objector / DO *(if hearing)* |
| 7 | **Hearing** *(if needed)* | **District Officer** | Decide objections on record | DO continues |
| 8 | **Rent Fixed → Arrears Computed** | **District Officer** | Fix rent with reasons; generate rent schedule & arrears ledger | Applicant + DO |
| 9 | Arrears clearance | **Applicant** pays · **DO** posts receipts / instalments | Clear outstanding arrears | **District Officer** |
| 10 | **Pending Administrator Approval** | **District Officer** forwards | Case ready for Administrator | **Administrator** |
| 11 | **Approved** | **Administrator** | Approve **within one month**, with reasons — Clause 3(ii)(d) | **District Officer** |
| 12 | **Agreement Execution** | **District Officer** | Nominee (if any), execute **tenancy agreement**, issue **regularization order** | — |
| 13 | **Regularized** | System end-state | Occupant recorded as **tenant** (not freehold allotment) | **Chairman / Secretary** *(reports only)* |

---

## After the District Officer — next steps

Once the DO has fixed rent and computed arrears:

1. **DO forwards** → `PENDING_ADMIN_APPROVAL` (Administrator’s one-month clock starts).
2. **Administrator** → Approve (with reasons) / Remand to DO / Reject.
3. **On Approve** → file returns to **DO** for tenancy agreement + regularization order.
4. **REGULARIZED** → Chairman / Secretary see it in reports only.

---

## Side paths (who intervenes)

| Situation | Who | Effect |
|-----------|-----|--------|
| Papers incomplete | **District Officer** may upload missing docs; or DO → **Returned (Deficient)** | Applicant or DO completes, then DO again |
| Wrong entry / correction | **Chairman only** (`records.correct`) | Secretary is view-only |
| Ineligible (e.g. possession after cut-off) | **District Officer** → **Rejected (Ineligible)** | Terminal |
| Court stay / litigation | **Legal Officer** → **Sub Judice** | Parked until stay lifted; then **District Officer** resumes |
| Administrator sends back | **Administrator** → **Remanded** | Back to **District Officer** (re-assess) |
| Administrator refuses | **Administrator** → **Rejected** | Terminal |
| Fraud / policy oversight | **Chairman** / **Auditor** | Oversight & reports — **not** the Clause 3(ii) deciding desk |

---

## Chain at a glance

```
Applicant
       │  basic particulars  OR  full 6-step submit
       ▼
District Officer (Deputy Administrator)
       │  (if basic: call & complete)
       │  scrutiny → inspection → assess → notice →
       │  objections/hearing → fix rent → arrears
       ▼
Administrator     ── approve with reasons (≤ 1 month)
       │
       ▼
District Officer  ── agreement + regularization order
       │
       ▼
REGULARIZED       ── Chairman / Secretary see it in live reports
```

**Routing rule:** the *property district* chosen on the form decides which DO receives the case.

---

## Demo logins (Lahore seed)

| Role | Email | Password |
|------|-------|----------|
| Applicant (fresh file) | `imran.shabbir@example.com` | `Imran@Portal2026` |
| District Officer / Deputy Admin | `do.lhr@etpb.gov.pk` | `Etpb@2026#Change` |
| Administrator | `admin.lhr@etpb.gov.pk` | `Etpb@2026#Change` |
| Legal (stays only) | `legal.lhr@etpb.gov.pk` | `Etpb@2026#Change` |

*Word flow: `docs/ETPB_Application_End_to_End_Flow.docx` · Detailed clicks: `docs/PLATFORM_END_TO_END_FLOW.md`*
