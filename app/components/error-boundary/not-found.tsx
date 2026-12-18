import { useId, useState } from "react";
import { Link } from "react-router";
import ArrowForwardRounded from "@mui/icons-material/ArrowForwardRounded";
import ChatBubbleRounded from "@mui/icons-material/ChatBubbleRounded";
import SearchRounded from "@mui/icons-material/SearchRounded";
import { BrandLogo } from "~/components/brand-logo/brand-logo";
import landing from "~/routes/landing.module.css";
import styles from "./not-found.module.css";

const destinations = [
  { label: "Explore industries", path: "/industries", keywords: "sectors business use cases" },
  { label: "Sign in", path: "/login", keywords: "login account workspace dashboard" },
  { label: "Privacy policy", path: "/privacy-policy", keywords: "data privacy" },
  { label: "Terms of service", path: "/terms", keywords: "legal terms" },
];

export function NotFound() {
  const [query, setQuery] = useState("");
  const searchId = useId();
  const words = query.trim().toLowerCase().split(/\s+/);
  const results = destinations.filter(({ label, keywords }) =>
    words.every((word) => (label.toLowerCase() + " " + keywords).includes(word)),
  );

  return (
    <div className={`${landing.page} ${styles.page}`}>
      <title>Page not found | Creative Connects</title>
      <header className={styles.header}>
        <Link to="/"><BrandLogo /></Link>
      </header>

      <main className={styles.layout} aria-labelledby="missing-title">
        <div className={styles.art} aria-hidden="true">
          <div className={styles.number}>
            <span>4</span>
            <span className={styles.bubble}>
              <ChatBubbleRounded />
              <span className={styles.dots}><i /><i /><i /></span>
            </span>
            <span>4</span>
          </div>
        </div>

        <div className={styles.content}>
          <h1 id="missing-title">Page not found</h1>
          <p>This link may have moved, or the address may be incorrect.</p>
          <Link to="/" className={landing.primaryButton}>
            Back to homepage <ArrowForwardRounded />
          </Link>

          <nav aria-label="Find another page" className={styles.finder}>
            <label htmlFor={searchId}>Find another page</label>
            <div className={styles.search}>
              <SearchRounded aria-hidden="true" />
              <input
                id={searchId}
                type="search"
                value={query}
                placeholder="Try “industries” or “sign in”"
                onChange={(event) => setQuery(event.target.value)}
              />
            </div>
            <p className={styles.srOnly} role="status">
              {results.length === 1 ? "1 page found" : `${results.length} pages found`}
            </p>
            {results.length ? (
              <ul className={styles.results}>
                {results.map(({ label, path }) => (
                  <li key={path}>
                    <Link to={path}>{label}<ArrowForwardRounded /></Link>
                  </li>
                ))}
              </ul>
            ) : (
              <p className={styles.empty}>No matching pages. Try a different search.</p>
            )}
          </nav>
        </div>
      </main>
    </div>
  );
}
