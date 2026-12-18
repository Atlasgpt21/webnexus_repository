HPF Club Platform Engine v0.2.0 — SAFE TEST FOUNDATION

1. Create a separate MySQL database on the hpf.gr Hostinger account.
2. Import database/schema.sql.
3. Put src outside public web root where possible.
4. Point the hpf.gr/subdomain document root to public/.
5. Configure environment variables server-side using .env.example as a reference.
6. Do NOT place SYNC_SHARED_SECRET in source control or ChatGPT.
7. sync.php accepts only HMAC-SHA256 signed JSON payloads.
8. Wildcard/subdomain DNS and Hostinger routing must be verified in the actual account before LIVE provisioning.

This package does not make Hostinger API calls and does not modify DNS.


R20.21.0: Content Studio / schema v2. Existing engine installs auto-create tenant_content, tenant_news and tenant_sponsors on first request. Upload/replace src + public files; no manual SQL migration required for an existing engine.
