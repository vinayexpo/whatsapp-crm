import { PassThrough } from "node:stream";
import { renderToPipeableStream } from "react-dom/server";
import { ServerRouter, type EntryContext } from "react-router";

// Finish React's stream so React Router's hydration-data scripts are emitted.
// renderToString leaves the SPA fallback waiting on an unclosed data stream.
export default function handleRequest(request: Request, status: number, headers: Headers, context: EntryContext): Promise<Response> {
  return new Promise((resolve, reject) => {
    const body = new PassThrough();
    const chunks: Buffer[] = [];
    let timer: ReturnType<typeof setTimeout>;
    body.on("data", (chunk: Buffer) => chunks.push(Buffer.from(chunk)));
    body.on("error", (error) => { clearTimeout(timer); reject(error); });
    body.on("end", () => {
      clearTimeout(timer);
      let html = Buffer.concat(chunks).toString("utf8");
      if (context.isSpaMode) {
        html = html.replace(/<meta name="robots" content="[^"]*"\s*\/>/, '<meta name="robots" content="noindex, nofollow"/>')
          .replace(/<link rel="canonical"[^>]*\/>/, '')
          .replace(/<script type="application\/ld\+json">[\s\S]*?<\/script>/g, '');
      }
      headers.set("Content-Type", "text/html; charset=utf-8");
      resolve(new Response(request.method === "HEAD" ? null : html, { status, headers }));
    });
    const { pipe, abort } = renderToPipeableStream(<ServerRouter context={context} url={request.url} />, {
      onAllReady() { pipe(body); },
      onShellError(error) { clearTimeout(timer); reject(error); },
      onError(error) { status = 500; console.error(error); },
    });
    timer = setTimeout(() => { abort(); }, 6000);
  });
}
