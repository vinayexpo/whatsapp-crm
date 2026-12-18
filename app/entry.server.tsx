import { renderToString } from "react-dom/server";
import { ServerRouter, type EntryContext } from "react-router";

// Public routes have no deferred loaders. Render their complete HTML at build time.
export default function handleRequest(request: Request, status: number, headers: Headers, context: EntryContext) {
  let html = renderToString(<ServerRouter context={context} url={request.url} />);
  if (context.isSpaMode) {
    // The shared shell serves login/private routes, never a public search page.
    html = html.replace(/<meta name="robots" content="[^"]*"\s*\/>/, '<meta name="robots" content="noindex, nofollow"/>')
      .replace(/<link rel="canonical"[^>]*\/>/, '')
      .replace(/<script type="application\/ld\+json">[\s\S]*?<\/script>/g, '');
  }
  headers.set("Content-Type", "text/html; charset=utf-8");
  return new Response(request.method === "HEAD" ? null : "<!DOCTYPE html>" + html, { status, headers });
}
