import { reactRouter } from "@react-router/dev/vite";
import { defineConfig } from "vite";

export default defineConfig({
  plugins: [reactRouter()],
  preview: { host: "127.0.0.1" },
  resolve: {
    tsconfigPaths: true,
  },
});
