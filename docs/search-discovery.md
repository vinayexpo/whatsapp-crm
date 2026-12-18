# Public search discovery

The production build generates sitemap.xml, robots.txt, llms.txt and llms-full.txt from the industry catalog and README feature list. Keep those sources accurate. Only the homepage, industry directory, 16 industry pages and legal pages belong in the sitemap. Private workspace data remains authenticated; robots rules are not access control.

Public pages are pre-rendered with readable HTML, canonical trailing-slash URLs, descriptions, Open Graph/Twitter metadata and truthful Organization, WebSite, WebPage, SoftwareApplication and industry breadcrumb structured data. No invented ratings, prices or customer claims are included. The SPA fallback and private routes use noindex. Login is not a search landing page.

Run npm run build, npm run typecheck, npm run test:discovery and the public route tests after changes. The discovery test requires the built HTML. Check production status codes and canonical URLs after deployment.

Submit https://creativeconnects.web.id/sitemap.xml in the verified Google Search Console and Bing Webmaster Tools properties. Ownership verification and provider indexing decisions remain external. llms.txt is an optional public reference; it is not a universal crawler standard or a guarantee of AI citations, training inclusion or search rankings. Google Search does not require llms.txt for its AI features.

The server renderer must finish React Router hydration-data streams. Do not replace streaming rendering with renderToString: the private SPA shell can remain blank. Validation checks both serialized data and stream closure. Smoke-test a direct /login visit for visible email/password fields after renderer changes.
