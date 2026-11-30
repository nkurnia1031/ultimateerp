# Exact-name Contact identity within a business

Treat non-deleted Contacts with the exact same non-blank name in one business as one party, even when their Contact ID, email, or phone differs. Whitespace-only names are blank. Keep the oldest Contact ID as canonical. Fill fields that are blank on the canonical Contact; preserve populated values and record differing incoming values for review. Combine customer and supplier roles as `both` when both records represent the same name. If a CRM lead matches an existing customer or supplier, keep the commercial Contact type and retain CRM records and assignments on the canonical ID. Contacts with the same name in different businesses remain separate.

Apply this rule to every Contact creation and import path, and enforce it in the database so concurrent requests cannot create another active Contact with the same name for that business. Keep relationship rows and operational records attached to the canonical Contact when an existing duplicate is reconciled.

**Status:** accepted for implementation, 2026-11-30.

**Consequences:** Exact name becomes the identity boundary, so two distinct parties with identical names inside one business are intentionally treated as one until a future identity model provides stronger disambiguation. A matching CRM lead may no longer appear in lead-only views after the canonical Contact takes a customer or supplier type; its CRM details and assignments remain attached. Existing populated values are never overwritten automatically; conflicting details require review. Soft-deleted Contacts do not block a new Contact with that name.
