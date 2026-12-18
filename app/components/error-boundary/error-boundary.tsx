import { isRouteErrorResponse } from "react-router";
import type { Route } from "../../+types/root";
import { NotFound } from "./not-found";
import styles from "./error-boundary.module.css";

export function ErrorBoundary({ error }: Route.ErrorBoundaryProps) {
  if (isRouteErrorResponse(error) && error.status === 404) return <NotFound />;

  let message = "Oops!";
  let details = "An unexpected error occurred.";
  let stack: string | undefined;

  if (isRouteErrorResponse(error)) {
    message = "Error";
    details = error.statusText || details;
  } else if (import.meta.env.DEV && error && error instanceof Error) {
    details = error.message;
    stack = error.stack;
  }

  return (
    <main className={styles.errorBoundary}>
      <div className={styles.errorContainer}>
        <h1 className={styles.errorTitle}>{message}</h1>
        <p className={styles.errorDetails}>{details}</p>

        {stack && (
          <div className={styles.errorStackWrapper}>
            <div className={styles.stackHeader}>
              <span className={styles.stackLabel}>Stack trace</span>
              <button
                className={styles.copyButton}
                onClick={() => {
                  navigator.clipboard.writeText(stack!);
                }}
              >
                Copy
              </button>
            </div>
            <pre className={styles.errorStack}>
              <code>{stack}</code>
            </pre>
          </div>
        )}
      </div>
    </main>
  );
}
