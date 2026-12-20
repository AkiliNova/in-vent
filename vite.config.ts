import { defineConfig } from "vite";
import react from "@vitejs/plugin-react-swc";
import path from "path";
import { componentTagger } from "lovable-tagger";
import { VitePWA } from "vite-plugin-pwa";

// Custom environment-aware plugin loader
function devOnly(plugin: any) {
  return process.env.NODE_ENV === "development" ? plugin : undefined;
}

export default defineConfig(({ mode }) => ({
  server: {
    host: "0.0.0.0",
    port: 8080,
    // Opt-in only: set TIKOOH_PROXY_API to an API base to develop against it
    // same-origin. The live API allows one browser origin, so without this a
    // dev page gets CORS-blocked and every list silently renders empty.
    // Dev server only — it has no effect on a build.
    ...(process.env.TIKOOH_PROXY_API
      ? {
          proxy: {
            "/api": {
              target: process.env.TIKOOH_PROXY_API,
              changeOrigin: true,
              secure: false,
            },
          },
        }
      : {}),
  },
  plugins: [
    react(),
    devOnly(componentTagger()), // Only in dev
    VitePWA({
      registerType: "autoUpdate",
      workbox: {
        maximumFileSizeToCacheInBytes: 4 * 1024 * 1024, // 4 MiB
        // A new deploy takes over on the next load instead of waiting for
        // every tab to close — otherwise visitors keep running an old build.
        skipWaiting: true,
        clientsClaim: true,
        cleanupOutdatedCaches: true,
        // API calls and uploaded images must never get the SPA shell.
        navigateFallbackDenylist: [/^\/api\//, /^\/storage\//],
      },
      includeAssets: ["favicon.png"], // your favicon
      manifest: {
        name: "Tenant Event App",
        short_name: "EventApp",
        description: "Tenant event management PWA",
        theme_color: "#4F46E5",
        background_color: "#ffffff",
        display: "standalone",
        icons: [
          {
            src: "public/favicon.png", // your PNG
            sizes: "192x192",
            type: "image/png",
          },
          {
            src: "public/favicon.png",
            sizes: "512x512",
            type: "image/png",
          },
        ],
      },
    }),
  ].filter(Boolean),
  resolve: {
    alias: {
      "@": path.resolve(__dirname, "./src"),
    },
  },
}));
