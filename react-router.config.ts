import { industries } from "./app/data/industries";
import type { Config } from "@react-router/dev/config";

export default {
  // Config options...
  // Server-side render by default, to enable SPA mode set this to `false`
  ssr: false,
  prerender: ["/", "/industries", ...industries.map(i => `/industries/${i.slug}`), "/privacy-policy", "/terms"],
  future: {
    unstable_optimizeDeps: true,
  },
} satisfies Config;
