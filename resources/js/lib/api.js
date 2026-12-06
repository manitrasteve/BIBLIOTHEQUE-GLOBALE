const API_URL = import.meta.env.VITE_API_URL || "/api";

function getToken() {
    return localStorage.getItem("bm_token");
}

// 401 alors qu'un jeton a été envoyé : session expirée ou révoquée. On retire le jeton et on prévient
// l'AuthProvider (« auth:expired ») qui ferme la session ; les routes protégées renvoient alors à la connexion.
// Requêtes sans jeton (connexion, pages publiques) : un 401 n'est qu'une erreur ordinaire.
// Jeton remplacé entre-temps (nouvelle connexion) : la réponse périmée ne touche pas à la nouvelle session.
export function handleUnauthorized(status, sentToken) {
    if (status !== 401 || !sentToken) return;
    if (getToken() !== sentToken) return;
    localStorage.removeItem("bm_token");
    window.dispatchEvent(new Event("auth:expired"));
}

// Une action a changé un compteur (notification lue, message supprimé…) : la cloche et les badges du menu se rechargent.
export const BADGES_CHANGED_EVENT = "bm:badges-changed";
export function notifyBadgesChanged() {
    window.dispatchEvent(new Event(BADGES_CHANGED_EVENT));
}

// Lecteur SSE générique (POST) : onDelta reçoit chaque fragment « delta » au fil de l'eau,
// retourne le payload de l'événement « done ». Partagé par les assistants (lecture et gestion).
async function streamSse(path, body, { onDelta } = {}) {
    const token = getToken();
    const response = await fetch(`${API_URL}${path}`, {
        method: "POST",
        headers: {
            Accept: "text/event-stream",
            "Content-Type": "application/json",
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
        body: JSON.stringify(body),
    });

    if (!response.ok || !response.body) {
        handleUnauthorized(response.status, token);
        let data = null;
        try {
            data = await response.json();
        } catch {
            // corps non JSON
        }
        const error = new Error(data?.message || "Une erreur est survenue.");
        error.status = response.status;
        error.data = data;
        throw error;
    }

    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = "";
    let done = null;

    while (true) {
        const { value, done: finished } = await reader.read();
        if (finished) break;

        buffer += decoder.decode(value, { stream: true }).replace(/\r\n/g, "\n");

        let index;
        while ((index = buffer.indexOf("\n\n")) !== -1) {
            const block = buffer.slice(0, index);
            buffer = buffer.slice(index + 2);

            let event = "message";
            let data = "";
            for (const line of block.split("\n")) {
                if (line.startsWith("event:")) event = line.slice(6).trim();
                else if (line.startsWith("data:")) data += line.slice(5).trim();
            }

            let payload = null;
            try {
                payload = data ? JSON.parse(data) : null;
            } catch {
                continue;
            }

            if (event === "delta") onDelta?.(payload?.text || "");
            else if (event === "done") done = payload;
            else if (event === "error") {
                const error = new Error(payload?.message || "Une erreur est survenue.");
                error.streamed = true;
                throw error;
            }
        }
    }

    if (!done) {
        const error = new Error("La réponse a été interrompue.");
        error.streamed = true;
        throw error;
    }

    return done;
}

async function request(
    path,
    { method = "GET", body, auth = true, headers = {} } = {},
) {
    const finalHeaders = {
        Accept: "application/json",
        ...headers,
    };

    if (body && !(body instanceof FormData)) {
        finalHeaders["Content-Type"] = "application/json";
    }

    const sentToken = auth ? getToken() : null;
    if (sentToken) finalHeaders.Authorization = `Bearer ${sentToken}`;

    const response = await fetch(`${API_URL}${path}`, {
        method,
        headers: finalHeaders,
        body:
            body instanceof FormData
                ? body
                : body
                  ? JSON.stringify(body)
                  : undefined,
    });

    const isJson = response.headers
        .get("content-type")
        ?.includes("application/json");

    const data = isJson ? await response.json() : await response.text();

    if (!response.ok) {
        handleUnauthorized(response.status, sentToken);
        const error = new Error(data?.message || "Une erreur est survenue.");
        error.status = response.status;
        error.data = data;
        throw error;
    }

    return data;
}

// Téléchargement d'un fichier protégé (export Excel…) : nom proposé par le serveur s'il en donne un.
async function downloadFile(path, params, fallbackName) {
    const query = new URLSearchParams(Object.entries(params).filter(([, value]) => value !== undefined && value !== "")).toString();
    const token = getToken();
    const response = await fetch(`${API_URL}${path}${query ? `?${query}` : ""}`, {
        headers: { Authorization: `Bearer ${token}` },
    });
    if (!response.ok) {
        handleUnauthorized(response.status, token);
        const error = new Error("Téléchargement impossible.");
        error.status = response.status;
        throw error;
    }
    const name = /filename="([^"]+)"/.exec(response.headers.get("Content-Disposition") || "")?.[1] || fallbackName;
    const url = URL.createObjectURL(await response.blob());
    const link = document.createElement("a");
    link.href = url;
    link.download = name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000); // révoqué après le démarrage du téléchargement
}

export const api = {
    // ---------------------------------------------------------
    // Public
    // ---------------------------------------------------------

    getLibraries: () => request("/libraries", { auth: false }),

    getLibrary: (id) => request(`/libraries/${id}`, { auth: false }),

    // { published: 1 } : seulement les catégories ayant au moins un document publié.
    getCategories: (params = {}) => {
        const query = new URLSearchParams(params).toString();
        return request(`/categories${query ? `?${query}` : ""}`, { auth: false });
    },

    getAuthors: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/authors${query ? `?${query}` : ""}`, { auth: false });
    },

    createAuthor: (data) =>
        request("/authors", {
            method: "POST",
            body: data,
        }),

    searchDocuments: (params) => {
        const query = new URLSearchParams(params).toString();

        // Jeton envoyé s'il existe : la réponse indique alors les favoris du lecteur (is_favorited).
        return request(`/documents?${query}`);
    },

    // ---------------------------------------------------------
    // Espace enseignant
    // ---------------------------------------------------------

    // Bibliographies de cours (adressées à une classe attribuée : établissement + niveau, parcours facultatif).
    getCourseLists: () => request("/course-lists"),
    getCourseList: (id) => request(`/course-lists/${id}`),
    createCourseList: (data) => request("/course-lists", { method: "POST", body: data }),
    updateCourseList: (id, data) => request(`/course-lists/${id}`, { method: "PUT", body: data }),
    deleteCourseList: (id) => request(`/course-lists/${id}`, { method: "DELETE" }),
    previewCourseListAudience: (data) => request("/course-lists/audience", { method: "POST", body: data }),
    addCourseListItem: (id, data) => request(`/course-lists/${id}/items`, { method: "POST", body: data }),
    updateCourseListItem: (id, itemId, data) => request(`/course-lists/${id}/items/${itemId}`, { method: "PUT", body: data }),
    removeCourseListItem: (id, itemId) => request(`/course-lists/${id}/items/${itemId}`, { method: "DELETE" }),
    getCourseListProgress: (id) => request(`/course-lists/${id}/progress`),
    remindCourseListItem: (id, itemId) => request(`/course-lists/${id}/items/${itemId}/remind`, { method: "POST" }),

    // Étudiant : lectures recommandées par les enseignants de sa classe.
    getMyCourseLists: () => request("/my-course-lists"),

    // Dépôts de supports de cours (FormData : PDF).
    getTeacherSubmissions: () => request("/teacher-submissions"),
    createTeacherSubmission: (formData) => request("/teacher-submissions", { method: "POST", body: formData }),
    resubmitTeacherSubmission: (id, formData) => request(`/teacher-submissions/${id}/resubmit`, { method: "POST", body: formData }),

    // Questions de révision générées par l'IA à partir des pages d'un document.
    generateRevisionQuestions: (slug, data) => request(`/documents/${slug}/revision-questions`, { method: "POST", body: data }),

    // Enseignant : paramètre de configuration (niveaux assurés dans son centre).
    getTeacherConfig: () => request("/teacher-config"),
    updateTeacherConfig: (levels) => request("/teacher-config", { method: "PUT", body: { levels } }),

    // Service Numérique : refus d'un dépôt d'enseignant (avec motif).
    rejectDocument: (id, reason) => request(`/documents/${id}/reject`, { method: "POST", body: { reason } }),

    // Profil lecteur : chiffres de lecture et catégories préférées.
    getReadingStats: () => request("/profile/reading-stats"),

    // Lecture personnelle : dernière page lue et notes par page.
    saveReadingProgress: (slug, page, totalPages) =>
        request(`/documents/${slug}/progress`, {
            method: "PUT",
            body: { page, total_pages: totalPages },
        }),
    getDocumentNotes: (slug) => request(`/documents/${slug}/notes`),
    createDocumentNote: (slug, data) =>
        request(`/documents/${slug}/notes`, { method: "POST", body: data }),
    updateDocumentNote: (id, data) =>
        request(`/notes/${id}`, { method: "PUT", body: data }),
    deleteDocumentNote: (id) => request(`/notes/${id}`, { method: "DELETE" }),

    // Documents proches (même catégorie, mots-clés ou auteurs).
    getSimilarDocuments: (slug) => request(`/documents/${slug}/similar`, { auth: false }),

    // Suggestions de la barre de recherche (titres + auteurs publiés).
    getSearchSuggestions: (q) =>
        request(`/documents/suggestions?${new URLSearchParams({ q })}`, { auth: false }),

    // Jeton envoyé s'il existe : le serveur (optional.auth) en déduit can_view_content et is_favorited.
    getDocument: (slug) => request(`/documents/${slug}`),

    // ---------------------------------------------------------
    // Demande publique de création de compte
    // ---------------------------------------------------------

    createAccountRequest: (data) =>
        request("/account-requests", {
            method: "POST",
            body: data,
            auth: false,
        }),

    verifyMemberAccount: (data) =>
        request("/account-requests/verify-member", {
            method: "POST",
            body: data,
            auth: false,
        }),

    recreateAccount: (data) =>
        request("/account-requests/recreate", {
            method: "POST",
            body: data,
            auth: false,
        }),

    getAccountRequest: (uuid) =>
        request(`/account-requests/${uuid}`, {
            auth: false,
        }),

    getSetupAccount: (token) =>
        request(`/account-requests/setup/${encodeURIComponent(token)}`, {
            auth: false,
        }),

    setupPassword: (token, data) =>
        request(`/account-requests/setup/${encodeURIComponent(token)}`, {
            method: "POST",
            body: data,
            auth: false,
        }),

    forgotPassword: (email) =>
        request("/forgot-password", {
            method: "POST",
            body: { email },
            auth: false,
        }),

    resetPassword: (data) =>
        request("/reset-password", {
            method: "POST",
            body: data,
            auth: false,
        }),

    // ---------------------------------------------------------
    // Authentification
    // ---------------------------------------------------------

    login: (email, password) =>
        request("/login", {
            method: "POST",
            body: {
                email,
                password,
            },
            auth: false,
        }),

    logout: () =>
        request("/logout", {
            method: "POST",
        }),

    me: () => request("/me"),

    changePassword: (data) =>
        request("/change-password", {
            method: "POST",
            body: data,
        }),

    getProfile: () => request("/profile"),

    updateProfile: (data) =>
        request("/profile", {
            method: "POST",
            body: data,
        }),

    updatePreferences: (data) =>
        request("/profile/preferences", {
            method: "PATCH",
            body: data,
        }),

    deleteProfilePhoto: () =>
        request("/profile/photo", {
            method: "DELETE",
        }),

    // ---------------------------------------------------------
    // Utilisateur connecté
    // ---------------------------------------------------------

    streamDocumentUrl: (slug) => `${API_URL}/documents/${slug}/stream`,

    // extra : { history: [{question, answer}], current_page }
    askAi: (slug, question, extra = {}) =>
        request(`/documents/${slug}/ask`, {
            method: "POST",
            body: {
                question,
                ...extra,
            },
        }),

    // Réponse en flux (SSE) : onDelta reçoit le texte au fil de l'eau ;
    // retourne l'objet final { answer, sources, image, meta }.
    // Erreurs : error.streamed = true si l'erreur vient du serveur pendant
    // le flux ; sinon la requête n'a pas pu démarrer (repli possible).
    askAiStream: async (slug, question, extra = {}, { onDelta } = {}) => {
        const token = getToken();
        const response = await fetch(`${API_URL}/documents/${slug}/ask-stream`, {
            method: "POST",
            headers: {
                Accept: "text/event-stream",
                "Content-Type": "application/json",
                ...(token ? { Authorization: `Bearer ${token}` } : {}),
            },
            body: JSON.stringify({ question, ...extra }),
        });

        if (!response.ok || !response.body) {
            handleUnauthorized(response.status, token);
            let data = null;
            try {
                data = await response.json();
            } catch {
                // corps non JSON
            }
            const error = new Error(data?.message || "Une erreur est survenue.");
            error.status = response.status;
            error.data = data;
            throw error;
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = "";
        let done = null;

        while (true) {
            const { value, done: finished } = await reader.read();
            if (finished) break;

            buffer += decoder.decode(value, { stream: true }).replace(/\r\n/g, "\n");

            let index;
            while ((index = buffer.indexOf("\n\n")) !== -1) {
                const block = buffer.slice(0, index);
                buffer = buffer.slice(index + 2);

                let event = "message";
                let data = "";
                for (const line of block.split("\n")) {
                    if (line.startsWith("event:")) event = line.slice(6).trim();
                    else if (line.startsWith("data:")) data += line.slice(5).trim();
                }

                let payload = null;
                try {
                    payload = data ? JSON.parse(data) : null;
                } catch {
                    continue;
                }

                if (event === "delta") onDelta?.(payload?.text || "");
                else if (event === "done") done = payload;
                else if (event === "error") {
                    const error = new Error(payload?.message || "Une erreur est survenue.");
                    error.streamed = true;
                    throw error;
                }
            }
        }

        if (!done) {
            const error = new Error("La réponse a été interrompue.");
            error.streamed = true;
            throw error;
        }

        return done;
    },

    getMyDashboard: () => request("/dashboard/me"),

    // ---------------------------------------------------------
    // Notifications
    // ---------------------------------------------------------

    // filters : { search, date, weekday, time_from, time_to } (valeurs vides ignorées).
    getNotifications: (page = 1, filters = {}) => {
        const query = new URLSearchParams({ page, ...Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== "" && v != null)) });
        return request(`/notifications?${query}`);
    },

    getUnreadNotificationCount: () => request("/notifications/unread-count"),

    // Compteur + dernière notification non lue (polling : toast à l'arrivée d'une nouveauté).
    getRecentNotifications: () => request("/notifications/recent"),

    // Compteurs du menu latéral (voir NavBadge).
    getNavBadges: () => request("/nav-badges"),

    markNotificationRead: (id) =>
        request(`/notifications/${id}/read`, {
            method: "POST",
        }),

    markNotificationUnread: (id) =>
        request(`/notifications/${id}/unread`, {
            method: "POST",
        }),

    markAllNotificationsRead: () =>
        request("/notifications/read-all", {
            method: "POST",
        }),

    // ---------------------------------------------------------
    // Bibliothécaire / Service Numérique / Administrateur
    // ---------------------------------------------------------

    getAccountRequests: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/account-requests${query ? `?${query}` : ""}`);
    },

    /*
     * Service Numérique :
     * crée une demande de création de compte
     * pour un étudiant, enseignant ou chercheur.
     */
    createAccountRequestByLibrarian: (data) =>
        request("/account-requests/by-librarian", {
            method: "POST",
            body: data,
        }),

    verifyAccountRequest: (id) =>
        request(`/account-requests/${id}/verify`, {
            method: "POST",
        }),

    rejectAccountRequest: (id, reason = "") =>
        request(`/account-requests/${id}/reject`, {
            method: "POST",
            body: {
                reason,
            },
        }),

    // ---------------------------------------------------------
    // Documents gérés
    // ---------------------------------------------------------

    getManagedDocuments: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/documents-manage${query ? `?${query}` : ""}`);
    },

    getManagedDocument: (id) => request(`/documents-manage/${id}`),

    // Personnel : PDF d'un document, quel que soit son statut, affiché dans `tab` (onglet ouvert au clic,
    // pour ne pas être bloqué par le navigateur). L'URL locale est libérée une fois le PDF chargé par l'onglet.
    openManagedDocumentPdf: async (id, tab) => {
        const token = getToken();
        const response = await fetch(`${API_URL}/documents-manage/${id}/stream`, {
            headers: { Authorization: `Bearer ${token}` },
        });
        if (!response.ok) {
            handleUnauthorized(response.status, token);
            const data = await response.json().catch(() => null);
            const error = new Error(data?.message || "Le PDF n'a pas pu être ouvert.");
            error.status = response.status;
            throw error;
        }
        const url = URL.createObjectURL(new Blob([await response.blob()], { type: "application/pdf" }));
        tab.location.href = url;
        setTimeout(() => URL.revokeObjectURL(url), 60000);
    },

    createDocument: (formData) =>
        request("/documents", {
            method: "POST",
            body: formData,
        }),

    // Couverture générée par IA (Pollinations) : lancement, puis état jusqu'à l'image.
    generateAiCover: (data) => request("/ai-covers", { method: "POST", body: data }),
    getAiCoverStatus: (requestId) => request(`/ai-covers/${requestId}`),

    // Paramètres → Apparence du site (administrateur).
    getThemeSettings: () => request("/admin/theme"),
    previewTheme: (colors) => request("/admin/theme/preview", { method: "POST", body: { colors } }),
    saveThemeDraft: (colors) => request("/admin/theme/draft", { method: "PUT", body: { colors } }),
    discardThemeDraft: () => request("/admin/theme/draft", { method: "DELETE" }),
    publishTheme: () => request("/admin/theme/publish", { method: "POST" }),
    restoreDefaultTheme: () => request("/admin/theme/restore-default", { method: "POST" }),
    getThemeVersions: () => request("/admin/theme/versions"),

    // Importation par Excel : modèle à télécharger (fichier binaire) et vérification d'un lot.
    downloadDocumentImportTemplate: async () => {
        const token = getToken();
        const response = await fetch(`${API_URL}/document-imports/template`, {
            headers: { Authorization: `Bearer ${token}` },
        });
        if (!response.ok) {
            handleUnauthorized(response.status, token);
            const error = new Error("Téléchargement du modèle impossible.");
            error.status = response.status;
            throw error;
        }
        const url = URL.createObjectURL(await response.blob());
        const link = document.createElement("a");
        link.href = url;
        link.download = "modele-import-documents.xlsx";
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000); // révoqué après le démarrage du téléchargement
    },

    // Exports Excel des listes (mêmes filtres que la liste affichée : carte sélectionnée, recherche).
    exportUsers: (params = {}) => downloadFile("/users/export", params, "utilisateurs.xlsx"),
    exportAccountRequests: (params = {}) => downloadFile("/account-requests/export", params, "demandes-de-compte.xlsx"),

    analyzeDocumentImport: (formData) =>
        request("/document-imports/analyze", {
            method: "POST",
            body: formData,
        }),

    updateDocument: (id, data) =>
        request(`/documents/${id}`, {
            method: data instanceof FormData ? "POST" : "PUT",
            body: data,
        }),

    publishDocument: (id) =>
        request(`/documents/${id}/publish`, {
            method: "POST",
        }),

    // Publication programmée : `scheduled_at` en ISO 8601 (heure UTC).
    scheduleDocument: (id, scheduledAt) =>
        request(`/documents/${id}/schedule`, {
            method: "POST",
            body: { scheduled_at: scheduledAt },
        }),

    unscheduleDocument: (id) =>
        request(`/documents/${id}/schedule`, {
            method: "DELETE",
        }),

    archiveDocument: (id) =>
        request(`/documents/${id}/archive`, {
            method: "POST",
        }),

    reindexDocument: (id) =>
        request(`/documents/${id}/reindex`, {
            method: "POST",
        }),

    deleteDocument: (id) =>
        request(`/documents/${id}`, {
            method: "DELETE",
        }),

    // ---------------------------------------------------------
    // Administrateur
    // ---------------------------------------------------------

    getAdminDashboard: () => request("/dashboard/admin"),
    // Graphiques de la page Statistiques et rapport mensuel : { months, establishment, month }
    getStatistics: (params = {}) => request(`/dashboard/statistics?${new URLSearchParams(params)}`),

    createLibrary: (data) =>
        request("/libraries", {
            method: "POST",
            body: data,
        }),

    // POST (et non PUT) : Laravel ne lit pas les fichiers d'un PUT multipart.
    updateLibrary: (id, data) =>
        request(`/libraries/${id}`, {
            method: "POST",
            body: data,
        }),

    deleteLibrary: (id) =>
        request(`/libraries/${id}`, {
            method: "DELETE",
        }),

    getLibrarians: () => request("/librarians"),
    resendLibrarianSetupLink: (id) => request(`/librarians/${id}/resend-setup-link`, { method: "POST" }),

    createLibrarian: (data) =>
        request("/librarians", {
            method: "POST",
            body: data,
        }),

    getPermissionLibrarians: () => request("/bibliothecaires"),

    getPermissions: () => request("/permissions"),

    getLibrarianPermissions: (id) => request(`/bibliothecaires/${id}/permissions`),

    updateLibrarianPermissions: (id, permissions) => request(`/bibliothecaires/${id}/permissions`, {
        method: "PUT",
        body: { permissions },
    }),

    getUsers: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/users${query ? `?${query}` : ""}`);
    },

    activateUser: (id) =>
        request(`/account-requests/users/${id}/activate`, {
            method: "POST",
        }),

    // Renvoi du lien de création du mot de passe depuis la fiche d'un utilisateur
    resendUserSetupLink: (id) => request(`/users/${id}/resend-setup-link`, { method: "POST" }),

    reactivateUser: (id) =>
        request(`/users/${id}/reactivate`, {
            method: "POST",
        }),

    deactivateUser: (id, reason) =>
        request(`/users/${id}/deactivate`, {
            method: "POST",
            body: {
                reason,
            },
        }),

    deleteUser: (id, reason) =>
        request(`/users/${id}`, {
            method: "DELETE",
            body: {
                reason,
            },
        }),

    createUserByAdmin: (data) =>
        request("/users/creer", {
            method: "POST",
            body: data,
        }),

    // Validation d'une demande par l'administrateur
    validateAccountRequest: (id) =>
        request(`/account-requests/${id}/validate`, {
            method: "POST",
        }),

    // Rejet d'une demande par l'administrateur
    adminRejectAccountRequest: (id, reason = "") =>
        request(`/account-requests/${id}/admin-reject`, {
            method: "POST",
            body: {
                reason,
            },
        }),

    // Validation de toutes les demandes vérifiées
    // Traitements groupés. `target` : { ids } (demandes cochées) ou { all: true, status, search } (toutes les
    // pages de la liste affichée). Sans cible : toutes les demandes à traiter.
    validateAllAccountRequests: (target = {}) =>
        request("/account-requests/validate-all", {
            method: "POST",
            body: target,
        }),

    // Service Numérique : vérification groupée des demandes non validées sélectionnées.
    verifyAllAccountRequests: (target) =>
        request("/account-requests/verify-all", {
            method: "POST",
            body: target,
        }),

    rejectAllAccountRequests: (target, reason) =>
        request("/account-requests/reject-all", {
            method: "POST",
            body: { ...target, reason },
        }),

    // Renvoi du lien de création du mot de passe (ex : lien expiré)
    resendSetupLink: (id) =>
        request(`/account-requests/${id}/resend-setup-link`, {
            method: "POST",
        }),

    getTrash: () => request("/trash"),

    restoreTrashUser: (id) =>
        request(`/trash/users/${id}/restore`, {
            method: "POST",
        }),

    restoreTrashDocument: (id) =>
        request(`/trash/documents/${id}/restore`, {
            method: "POST",
        }),

    forceTrashUser: (id) =>
        request(`/trash/users/${id}`, {
            method: "DELETE",
        }),

    forceTrashDocument: (id) =>
        request(`/trash/documents/${id}`, {
            method: "DELETE",
        }),

    emptyTrash: () =>
        request("/trash", {
            method: "DELETE",
        }),

    // ---------------------------------------------------------
    // Statistiques / Engagement
    // ---------------------------------------------------------

    getEngagementStats: () => request("/engagement-stats"),

    getFeedbacks: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/feedbacks${query ? `?${query}` : ""}`);
    },

    replyFeedback: (id, data) =>
        request(`/feedbacks/${id}/reply`, {
            method: "POST",
            body: data,
        }),

    deleteFeedback: (id) =>
        request(`/feedbacks/${id}`, {
            method: "DELETE",
        }),

    clearFeedbacks: () =>
        request("/feedbacks/clear-all", {
            method: "DELETE",
        }),

    getProblemReports: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/problem-reports${query ? `?${query}` : ""}`);
    },

    replyProblemReport: (id, data) =>
        request(`/problem-reports/${id}/reply`, {
            method: "POST",
            body: data,
        }),

    deleteProblemReport: (id) =>
        request(`/problem-reports/${id}`, {
            method: "DELETE",
        }),

    clearProblemReports: () =>
        request("/problem-reports/clear-all", {
            method: "DELETE",
        }),

    // ---------------------------------------------------------
    // Messages administrateur
    // ---------------------------------------------------------

    getAdminMessages: (page = 1, filters = {}) => {
        const query = new URLSearchParams({ page, ...Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== "" && v != null)) });
        return request(`/admin-messages?${query}`);
    },

    getMessageRecipients: () => request("/admin-messages/recipients"),

    sendAdminMessage: (data) =>
        request("/admin-messages", {
            method: "POST",
            body: data,
        }),

    deleteAdminMessage: (id) =>
        request(`/admin-messages/${id}`, {
            method: "DELETE",
        }),

    clearAdminMessageHistory: () =>
        request("/admin-messages", {
            method: "DELETE",
        }),

    // ---------------------------------------------------------
    // Messages utilisateur
    // ---------------------------------------------------------

    // filters : { search, sender_role, date, time_from, time_to, weekday } (valeurs vides ignorées).
    getMessages: (page = 1, filters = {}) => {
        const query = new URLSearchParams({ page, ...Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== "" && v != null)) });
        return request(`/messages?${query}`);
    },

    markMessageRead: (id) =>
        request(`/messages/${id}/read`, {
            method: "POST",
        }),

    deleteMessage: (id) =>
        request(`/messages/${id}`, {
            method: "DELETE",
        }),

    clearMessages: () =>
        request("/messages", {
            method: "DELETE",
        }),

    // ---------------------------------------------------------
    // Discussions Service Numérique
    // ---------------------------------------------------------

    getStaffLibrarians: () => request("/staff-discussions/librarians"),

    getMyStaffConversation: () => request("/staff-discussions/my-conversation"),

    getStaffConversation: (librarianId) =>
        request(`/staff-discussions/conversation/${librarianId}`),

    getStaffMessages: (conversationId) =>
        request(`/staff-discussions/${conversationId}/messages`),

    sendStaffMessage: (data) =>
        request("/staff-discussions/messages", {
            method: "POST",
            body: data,
        }),

    markStaffMessageRead: (id) =>
        request(`/staff-discussions/messages/${id}/read`, {
            method: "POST",
        }),

    deleteStaffMessage: (id) =>
        request(`/staff-discussions/messages/${id}`, {
            method: "DELETE",
        }),

    clearStaffHistory: () =>
        request("/staff-discussions/history", {
            method: "DELETE",
        }),

    // ---------------------------------------------------------
    // Actualités du site
    // ---------------------------------------------------------

    getSiteUpdates: (page = 1) =>
        request(`/site-updates?page=${page}`, {
            auth: false,
        }),

    createSiteUpdate: (data) =>
        request("/site-updates", {
            method: "POST",
            body: data,
        }),

    // ---------------------------------------------------------
    // Favoris
    // ---------------------------------------------------------

    getFavorites: (page = 1) => request(`/favorites?page=${page}`),

    // ---------------------------------------------------------
    // Consultations / IA
    // ---------------------------------------------------------

    getMyConsultations: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/mes-consultations${query ? `?${query}` : ""}`);
    },

    getMyAiQueries: () => request("/mes-questions-ia"),

    getMyReadings: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/mes-lectures${query ? `?${query}` : ""}`);
    },

    // ---------------------------------------------------------
    // Espace chercheur : historique des recherches + veille
    // ---------------------------------------------------------

    getMySearches: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/research/searches${query ? `?${query}` : ""}`);
    },

    saveSearch: (data) =>
        request("/research/searches", { method: "POST", body: data }),

    deleteSearch: (id) =>
        request(`/research/searches/${id}`, { method: "DELETE" }),

    clearSearches: () => request("/research/searches", { method: "DELETE" }),

    getWatchTopics: () => request("/research/watch-topics"),

    addWatchTopic: (data) =>
        request("/research/watch-topics", { method: "POST", body: data }),

    deleteWatchTopic: (id) =>
        request(`/research/watch-topics/${id}`, { method: "DELETE" }),

    markWatchTopicSeen: (id) =>
        request(`/research/watch-topics/${id}/seen`, { method: "POST" }),

    getWatchTopicDocuments: (id, params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(
            `/research/watch-topics/${id}/documents${query ? `?${query}` : ""}`,
        );
    },

    getAdminConsultations: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/consultations${query ? `?${query}` : ""}`);
    },

    getAdminAiQueries: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/ai-queries${query ? `?${query}` : ""}`);
    },

    getAdminFavorites: (params = {}) => {
        const query = new URLSearchParams(params).toString();

        return request(`/all-favorites${query ? `?${query}` : ""}`);
    },

    toggleFavorite: (slug) =>
        request(`/documents/${slug}/favorite`, {
            method: "POST",
        }),

    // ---------------------------------------------------------
    // Feedback / signalement
    // ---------------------------------------------------------

    createFeedback: (data) =>
        request("/feedbacks", {
            method: "POST",
            body: data,
        }),

    createProblemReport: (data) =>
        request("/problem-reports", {
            method: "POST",
            body: data,
        }),

    // ---------------------------------------------------------
    // Journal d'activité
    // ---------------------------------------------------------

    // Valeurs vides ignorées ; un tableau (ex. actions) est envoyé en actions[]=…
    getActivityLogs: (params = {}) => {
        const search = new URLSearchParams();
        Object.entries(params).forEach(([key, value]) => {
            if (Array.isArray(value)) value.forEach((v) => search.append(`${key}[]`, v));
            else if (value !== "" && value != null) search.append(key, value);
        });
        const query = search.toString();

        return request(`/activity-logs${query ? `?${query}` : ""}`);
    },

    // ---------------------------------------------------------
    // Assistant IA pour l'administration (administrateur)
    // ---------------------------------------------------------

    askAdminAssistant: (question, history = []) =>
        request("/assistant/admin", {
            method: "POST",
            body: { question, history },
        }),

    // Assistant du bibliothécaire : périmètre = sa bibliothèque, imposé par le serveur.
    askLibrarianAssistant: (question, history = []) =>
        request("/assistant/librarian", {
            method: "POST",
            body: { question, history },
        }),

    // Variantes streamées (SSE) : la réponse s'affiche mot à mot. onDelta reçoit chaque fragment ;
    // la valeur retournée contient { ok, model, sources } une fois le flux terminé.
    askAdminAssistantStream: (question, history = [], { onDelta } = {}) =>
        streamSse("/assistant/admin/stream", { question, history }, { onDelta }),

    askLibrarianAssistantStream: (question, history = [], { onDelta } = {}) =>
        streamSse("/assistant/librarian/stream", { question, history }, { onDelta }),

    // ---------------------------------------------------------
    // Page d'accueil configurable
    // ---------------------------------------------------------

    // Public : dernière version publiée (sections = null → contenu par défaut).
    getHomepage: () => request("/homepage", { auth: false }),

    // Administrateur : brouillon, publication, historique.
    getHomepageAdmin: () => request("/admin/homepage"),

    saveHomepageDraft: (sections) =>
        request("/admin/homepage/draft", { method: "PUT", body: { sections } }),

    discardHomepageDraft: () =>
        request("/admin/homepage/draft", { method: "DELETE" }),

    publishHomepage: () =>
        request("/admin/homepage/publish", { method: "POST" }),

    uploadHomepageImage: (file) => {
        const data = new FormData();
        data.append("image", file);
        return request("/admin/homepage/images", { method: "POST", body: data });
    },

    getHomepageVersions: (page = 1) =>
        request(`/admin/homepage/versions?page=${page}`),

    getHomepageVersion: (version) =>
        request(`/admin/homepage/versions/${version}`),

    restoreHomepageVersion: (version) =>
        request(`/admin/homepage/versions/${version}/restore`, { method: "POST" }),
};

export { API_URL };
