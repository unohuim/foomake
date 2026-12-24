# Customer product portal

The Foomake customer workspace uses the tenant authorized by the verified session. Catalog availability and entitlement are independent. Discover lists the MRP service, published publisher products, and an IQ listing labeled Coming soon while its public release is pending. Referrals Pro pricing uses the existing provider-verified catalog endpoint. Paid subscriptions and assignments use the existing local billing projection. MRP trial activation remains the existing explicit, password-confirmed workflow. MRP renewal details come from the tenant's bound Stripe subscription when available.

## Installation inventory handoff

A connected WordPress administrator can request a snapshot of installed Foomake plugins from IQ Sites. IQ sends only the allowlisted plugin slug, installed version and local activation state to `PUT /api/commercial/v1/installation/product-inventory` using its existing installation bearer. The account and installation come from the bearer. Absent plugins are omitted. Successful snapshots replace the previous snapshot, are tied to the declared site, and display their observation date. A disconnected or changed site cannot make a past snapshot appear current. Older IQ versions continue to connect and show the IQ connection, but only compatible versions can report the Free installation and its version.

The snapshot serves the customer's own inventory. It does not opt a merchant into analytics, update a license or create an entitlement. Anonymous directory statistics never identify an installed site. The integration leaves the existing authentication and release submission workflows unchanged.

## Acceptance evidence

On December 24, 2026, production publisher commit `ff62021` passed a browser rehearsal with an isolated WordPress store and a newly verified test account. IQ reported its own version and Referrals Free 0.30.4 using the live installation credential. Referrals Free appeared in My Products before any premium purchase. Discover displayed the live USD and CAD Referrals Pro prices, marked IQ's public listing Coming soon, and linked to the existing MRP billing view. The MRP trial was absent before password confirmation. After confirming, the trial appeared in My Products and Subscriptions, with its UTC expiry and an Open MRP action. Desktop and mobile evidence was captured for each view.

The paid plugin subscription, multiple platform badges and tenant isolation were covered by the Laravel regression suite. The WordPress tests exercised local inventory reporting and the existing connection workflow. No live payment or Farmly trial was initiated. At the time of qualification, Farmly had a current connection, an unused MRP trial and no submitted product inventory. To qualify Farmly's Free inventory, install the separate IQ 0.2.25 acceptance build and use **Sites → Sync installed products**.
