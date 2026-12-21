import { useEffect, useState } from "react";
import { apiRequest } from "~/utils/api-client";

export type SavedPreviewCase = { id: string; name: string };

export function usePreviewCases<T extends SavedPreviewCase>(endpoint: string) {
  const [cases, setCases] = useState<T[]>([]);
  const [busy, setBusy] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let current = true;
    setCases([]);
    setBusy(true);
    setError("");
    apiRequest<{ data: T[] }>(endpoint)
      .then(({ data }) => { if (current) setCases(data); })
      .catch((failure: unknown) => { if (current) setError(failure instanceof Error ? failure.message : "Could not load saved tests."); })
      .finally(() => { if (current) setBusy(false); });
    return () => { current = false; };
  }, [endpoint]);

  async function change(method: "POST" | "DELETE", value: Omit<T, "id"> | string) {
    setBusy(true);
    setError("");
    try {
      const { data } = await apiRequest<{ data: T[] }>(typeof value === "string" ? endpoint + "/" + value : endpoint, {
        method,
        ...(typeof value === "string" ? {} : { body: JSON.stringify(value) }),
      });
      setCases(data);
      return true;
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Could not update saved tests.");
      return false;
    } finally {
      setBusy(false);
    }
  }

  return { cases, busy, error, change };
}
