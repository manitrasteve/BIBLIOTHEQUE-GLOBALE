import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";

export default defineConfig({
    plugins: [
        laravel({
            input: ["resources/css/app.css", "resources/js/main.jsx"],
            refresh: true,
        }),
        react(),
        tailwindcss(),
    ],
    build: {
        rollupOptions: {
            output: {
                // React et le routeur changent rarement : un fichier à part reste en cache du navigateur
                // d'une mise à jour du site à l'autre (seul le code de l'application est retéléchargé).
                manualChunks(id) {
                    if (/node_modules[\\/](react|react-dom|scheduler|react-router|react-router-dom)[\\/]/.test(id)) {
                        return "vendor-react";
                    }
                },
            },
        },
    },
    server: {
        host: "0.0.0.0",
        // Le site (port 8000) charge les scripts de Vite (port 5173) : sans cette autorisation, Vite
        // n'accepte que localhost et la page reste bloquée sur « Chargement » quand on l'ouvre par
        // l'adresse Wi-Fi (10.x.x.x, 192.168.x.x…), depuis le PC comme depuis un téléphone.
        cors: {
            origin: /^https?:\/\/(localhost|127\.0\.0\.1|10\.\d+\.\d+\.\d+|192\.168\.\d+\.\d+|172\.(1[6-9]|2\d|3[01])\.\d+\.\d+)(:\d+)?$/,
        },
        hmr: {
            host: "10.165.41.220",
        },
        watch: {
            ignored: ["**/storage/framework/views/**"],
        },
    },
});
