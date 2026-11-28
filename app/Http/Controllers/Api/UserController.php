<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountRequest;
use App\Models\User;
use App\Models\MemberRegistry;
use App\Services\ActivityLogService;
use App\Support\BackgroundMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

// Nouveau contrôleur (n'existait pas dans les phases précédentes).
// Réservé à l'administrateur — voir routes.api.snippet.php pour l'enregistrement.
class UserController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->membersQuery();

        // Compteurs : mêmes comptes que la liste (étudiants, enseignants, chercheurs ; corbeille exclue) et même
        // recherche, mais sans les filtres de rôle / d'état, pour que chaque compteur garde son propre nombre.
        $counted = clone $query;
        $this->applySearch($counted, $request->get('search'));
        $counts = $this->userCounts($counted);

        $this->applyFilters($query, $request);

        $page = $query->paginate(20);
        $awaiting = $this->awaitingPasswordIds($page->getCollection());
        $page->getCollection()->each(fn (User $user) => $user->setAttribute('awaiting_password', in_array($user->id, $awaiting, true)));

        return response()->json([...$page->toArray(), 'counts' => $counts]);
    }

    /**
     * Comptes qui n'ont pas encore créé leur mot de passe et ont un lien de création en cours (même expiré) :
     * demande validée (lien de la demande) ou compte réactivé (lien de réinitialisation « création »).
     * Un compte désactivé n'en a plus : la désactivation supprime ces liens.
     */
    private function awaitingPasswordIds($users): array
    {
        $candidates = $users->filter(fn (User $user) => $user->password_set_at === null);
        if ($candidates->isEmpty()) {
            return [];
        }

        $fromRequests = AccountRequest::whereIn('created_user_id', $candidates->pluck('id'))
            ->where('status', 'validee')
            ->whereNotNull('setup_token_hash')
            ->pluck('created_user_id')
            ->all();
        $resetEmails = DB::table('password_reset_tokens')
            ->whereIn('email', $candidates->pluck('email'))
            ->pluck('email')
            ->all();

        return $candidates
            ->filter(fn (User $user) => in_array($user->id, $fromRequests) || in_array($user->email, $resetEmails, true))
            ->pluck('id')
            ->all();
    }

    /** Renvoi du lien de création du mot de passe depuis la fiche d'un utilisateur qui ne l'a pas encore créé. */
    public function resendSetupLink(Request $request, User $user)
    {
        if (! in_array($user->id, $this->awaitingPasswordIds(collect([$user])), true)) {
            return response()->json(['message' => 'Cet utilisateur a déjà créé son mot de passe.'], 422);
        }

        // Compte issu d'une demande validée : on renouvelle le lien de la demande (même e-mail, même page).
        $accountRequest = AccountRequest::where('created_user_id', $user->id)
            ->where('status', 'validee')
            ->whereNotNull('setup_token_hash')
            ->latest()
            ->first();
        if ($accountRequest) {
            return app(AccountRequestController::class)->sendSetupMail($request, $accountRequest);
        }

        // Compte réactivé : nouveau lien de réinitialisation « création » (remplace le précédent).
        $this->sendCreationLink($user, 'Création de votre mot de passe', [
            'heading' => 'Création de votre mot de passe',
            'paragraphs' => [
                "Bonjour {$user->name},",
                'Voici un nouveau lien pour créer le mot de passe de votre compte.',
            ],
        ], $request->user());

        ActivityLogService::log($request->user()->id, 'renvoi_lien_creation_mot_de_passe', $user->name, $user);

        return response()->json(['message' => "Le lien de création du mot de passe a été renvoyé à {$user->email}."]);
    }

    /**
     * Nouveau lien de création du mot de passe (table des liens de réinitialisation), envoyé par e-mail
     * en arrière-plan. Si l'envoi échoue, $notify (l'administrateur) reçoit une notification.
     */
    public function sendCreationLink(User $user, string $subject, array $content, ?User $notify = null): void
    {
        $token = Str::random(64);
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => \Illuminate\Support\Facades\Hash::make($token), 'created_at' => now()]
        );
        $url = rtrim(config('app.url'), '/').'/reinitialiser-mot-de-passe?token='.urlencode($token).'&email='.urlencode($user->email).'&type=creation'; // même page que la réinitialisation, avec le vocabulaire « créer »

        $email = $user->email;
        $data = [
            ...$content,
            'buttonLabel' => 'Créer mon mot de passe',
            'buttonUrl' => $url,
            'note' => 'Ce lien est valable pendant ' . AccountRequest::SETUP_LINK_HOURS . ' heures.',
        ];
        BackgroundMail::send(
            static fn () => Mail::send('emails.notice', $data, fn ($message) => $message->to($email)->subject($subject)),
            $notify,
            "Le lien de création du mot de passe n’a pas pu être envoyé à {$email} (serveur de messagerie injoignable). Utilisez « Renvoyer le lien » depuis la gestion des utilisateurs.",
            $user
        );
    }

    /** Comptes membres (étudiants, enseignants, chercheurs), corbeille exclue, du plus récent au plus ancien. */
    private function membersQuery()
    {
        return User::with('library:id,name')->whereIn('role', ['etudiant', 'enseignant', 'chercheur'])->orderByDesc('created_at');
    }

    private function applySearch($query, mixed $search): void
    {
        // « ?search[]=… » (tableau) est ignoré au lieu de provoquer une erreur 500.
        if ($search = trim(is_scalar($search) ? (string) $search : '')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', \App\Support\Like::contains($search))->orWhere('email', 'like', \App\Support\Like::contains($search))->orWhere('matricule', 'like', \App\Support\Like::contains($search));
            });
        }
    }

    /** Filtres de la liste : carte sélectionnée (rôle ou état) et recherche. */
    private function applyFilters($query, Request $request): void
    {
        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->get('is_active'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($role = $request->get('role')) {
            $query->where('role', $role);
        }
        $this->applySearch($query, $request->get('search'));
    }

    /** Export Excel de la liste affichée (mêmes filtres), toutes les pages. */
    public function export(Request $request)
    {
        $query = $this->membersQuery();
        $this->applyFilters($query, $request);
        $users = $query->get();
        $awaiting = $this->awaitingPasswordIds($users);
        $roles = ['etudiant' => 'Étudiant', 'enseignant' => 'Enseignant', 'chercheur' => 'Chercheur'];

        $rows = [['Nom complet', 'Adresse e-mail', 'Téléphone', 'Rôle', 'Numéro de compte', 'Établissement', 'Statut', 'Mot de passe créé', 'Créé le']];
        foreach ($users as $user) {
            $rows[] = [
                (string) $user->name,
                (string) $user->email,
                (string) $user->phone,
                $roles[$user->role] ?? (string) $user->role,
                (string) $user->matricule,
                (string) ($user->school ?: $user->faculty),
                $user->is_active ? 'Actif' : 'Désactivé',
                $user->password_set_at ? 'Oui' : (in_array($user->id, $awaiting, true) ? 'Non (lien envoyé)' : 'Non'),
                $user->created_at?->timezone(config('app.display_timezone'))->format('d/m/Y H:i') ?? '',
            ];
        }

        return $this->xlsxResponse('Utilisateurs', $rows, [28, 32, 18, 14, 18, 30, 12, 20, 18], 'utilisateurs');
    }

    /** Classeur Excel à une feuille, en téléchargement. */
    private function xlsxResponse(string $sheet, array $rows, array $widths, string $filename)
    {
        $content = \App\Support\SimpleXlsx::build([[
            'name' => $sheet,
            'rows' => $rows,
            'widths' => $widths,
            'header' => true,
            'textColumns' => array_keys($rows[0]), // numéros (téléphone, compte) gardés tels quels
        ]]);

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'-'.now(config('app.display_timezone'))->format('Y-m-d').'.xlsx"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function userCounts($scoped): array
    {
        $byRole = $scoped->reorder()->toBase()->selectRaw('role, COUNT(*) AS total')->groupBy('role')->pluck('total', 'role');
        $active = (clone $scoped)->reorder()->where('is_active', true)->count();
        $total = (int) $byRole->sum();

        // Comptes gérés sur leurs propres pages : affichés à titre indicatif, hors du total de cette liste.
        $others = User::query()->whereIn('role', ['bibliothecaire', 'administrateur'])->selectRaw('role, COUNT(*) AS total')->groupBy('role')->pluck('total', 'role');

        return [
            'total' => $total,
            'etudiant' => (int) ($byRole['etudiant'] ?? 0),
            'enseignant' => (int) ($byRole['enseignant'] ?? 0),
            'chercheur' => (int) ($byRole['chercheur'] ?? 0),
            'actifs' => $active,
            'inactifs' => $total - $active,
            'hors_total' => [
                'bibliothecaire' => (int) ($others['bibliothecaire'] ?? 0),
                'administrateur' => (int) ($others['administrateur'] ?? 0),
            ],
        ];
    }

    public function reactivate(Request $request, User $user)
    {
        // Déjà actif (deux onglets, double clic) : rien à faire — sinon le mot de passe que l'utilisateur
        // vient de créer serait effacé et ses sessions fermées.
        if ($user->is_active) {
            return response()->json($user);
        }

        // L'ancien hash est écrasé pour forcer le passage par le lien de création reçu par e-mail
        // (sinon l'utilisateur pourrait se reconnecter avec son mot de passe d'avant la désactivation).
        $user->update([
            'is_active' => true,
            'password' => \Illuminate\Support\Facades\Hash::make(Str::random(64)),
            'password_set_at' => null,
        ]);
        $user->tokens()->delete(); // l'utilisateur doit se reconnecter avec son nouveau mot de passe
        if ($registry = MemberRegistry::where('user_id', $user->id)->first()) {
            $registry->update(['status' => 'desactive']);
        }

        ActivityLogService::log($request->user()->id, 'reactivation_compte', $user->name, $user);

        $this->sendCreationLink($user, 'Votre compte a été réactivé', [
            'heading' => 'Votre compte a été réactivé',
            'paragraphs' => [
                "Bonjour {$user->name},",
                'Votre compte a été réactivé.',
                'Vous pouvez maintenant créer votre mot de passe.',
            ],
        ], $request->user());

        // Même forme que la liste : la fiche « Voir » affiche aussitôt le bouton de renvoi du lien.
        $user->setAttribute('awaiting_password', true);

        return response()->json($user);
    }

    public function deactivate(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        abort_if($user->id === $request->user()->id, 422, 'Vous ne pouvez pas désactiver votre propre compte.');

        $user->update(['is_active' => false]);
        // Sans cela, un compte désactivé resterait connecté (favoris, messages, profil…) jusqu'à sa déconnexion.
        $user->tokens()->delete();
        // Un lien de réinitialisation encore valide ne doit pas survivre à la désactivation.
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        // Idem pour le lien de création du mot de passe : il réactiverait le compte (setupPassword).
        \App\Models\AccountRequest::where('created_user_id', $user->id)
            ->whereNotNull('setup_token_hash')
            ->update(['setup_token_hash' => null, 'previous_setup_token_hash' => null, 'setup_expires_at' => null]);
        \App\Services\NotificationService::send($user, 'compte_desactive', 'Compte désactivé', "Votre compte a été désactivé. Raison : {$data['reason']}", $user);

        if ($registry = MemberRegistry::where('user_id', $user->id)->first()) {
            $registry->update(['status' => 'desactive']);
        }

        ActivityLogService::log($request->user()->id, 'desactivation_compte', "{$user->name} — Raison : {$data['reason']}", $user);

        $this->sendMail(
            $user->email,
            'Votre compte a été désactivé',
            [
                'heading' => 'Votre compte a été désactivé',
                'paragraphs' => [
                    "Bonjour {$user->name},",
                    'Votre compte a été désactivé par l’administrateur.',
                    "Motif : {$data['reason']}",
                ],
            ]
        );

        return response()->json($user);
    }

    // Suppression définitive. Protégée : on ne peut pas se supprimer
    // soi-même, ni supprimer le dernier administrateur, et un utilisateur
        public function destroy(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        abort_if($user->id === $request->user()->id, 422, 'Vous ne pouvez pas supprimer votre propre compte.');

        // La suppression totale n'est autorisée que pour les comptes
        // utilisateur classiques (étudiant, enseignant, chercheur).
                if (in_array($user->role, ['administrateur','bibliothecaire'], true)) {
            abort(422, "Un compte {$user->role} ne peut pas être supprimé, seulement désactivé.");
        }

        $name = $user->name;
        $email = $user->email;

        ActivityLogService::log($request->user()->id, 'suppression_utilisateur', "{$name} — Raison : {$data['reason']}", $user);

        $this->sendMail(
            $email,
            'Votre compte a été supprimé',
            [
                'heading' => 'Votre compte a été supprimé',
                'paragraphs' => [
                    "Bonjour {$name},",
                    'Votre compte de la Bibliothèque Numérique a été supprimé par l’administrateur.',
                    "Motif : {$data['reason']}",
                ],
            ]
        );

        if ($registry = MemberRegistry::where('user_id', $user->id)->first()) {
            $registry->update(['user_id' => null, 'status' => 'supprime']);
        }

        \App\Services\NotificationService::send($user, 'compte_supprime', 'Compte supprimé', "Votre compte a été supprimé. Raison : {$data['reason']}", $user);
        // Les jetons survivent au soft delete : ils redeviendraient valides après une restauration.
        $user->tokens()->delete();
        // De même pour un lien de mot de passe : il redeviendrait valable après une restauration.
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        $user->delete();

        return response()->json(['message' => 'Utilisateur supprimé. Son numéro de compte reste conservé dans l’historique et ne sera jamais réattribué.']);
    }
    // E-mail d'information en arrière-plan : un échec est journalisé sans ralentir ni bloquer l'action.
    private function sendMail(string $email, string $subject, array $content): void
    {
        BackgroundMail::send(static fn () => Mail::send('emails.notice', $content, fn ($message) => $message->to($email)->subject($subject)));
    }
}
