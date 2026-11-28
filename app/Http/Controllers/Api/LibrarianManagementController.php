<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountRequest;
use App\Models\MemberRegistry;
use App\Models\User;
use App\Rules\AvailableEmail;
use App\Services\AccountProvisioner;
use App\Services\ActivityLogService;
use App\Support\BackgroundMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class LibrarianManagementController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        return response()->json(
            User::where('role', 'bibliothecaire')->orderByDesc('created_at')->get()
        );
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $data = $request->validate([
            'last_name' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', new AvailableEmail()],
            'phone' => ['required', 'string', 'max:50'],
            'address' => ['required', 'string', 'max:255'],
            'gender' => ['required', 'in:masculin,feminin'],
            'cin_number' => ['required', 'digits:12'],
            'cin_issued_at' => ['required', 'date', 'before_or_equal:' . \App\Support\LocalDate::today()],
        ]);

        // Compte, numéro de compte et registre : tout ou rien (l'e-mail part ensuite, hors transaction).
        $user = \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => trim(($data['first_name'] ?? '') . ' ' . $data['last_name']),
                'email' => mb_strtolower(trim($data['email'])),
                'password' => Hash::make(Str::random(64)),
                'password_set_at' => null,
                'role' => 'bibliothecaire',
                'address' => $data['address'],
                'phone' => $data['phone'],
                'gender' => $data['gender'],
                'cin_number' => $data['cin_number'],
                'cin_issued_at' => $data['cin_issued_at'],
                'is_active' => false,
            ]);

            // Numéro de compte issu de la séquence verrouillée (jamais réutilisé).
            $matricule = User::generateNumeroCompte('bibliothecaire');
            $user->update(['matricule' => $matricule]);

            MemberRegistry::create([
                'matricule' => $matricule,
                'user_id' => $user->id,
                'role' => 'bibliothecaire',
                'last_name' => $data['last_name'],
                'first_name' => $data['first_name'] ?? '', // prénom facultatif
                'email' => $user->email,
                'phone' => $user->phone,
                'address' => $user->address,
                'gender' => $user->gender,
                'status' => 'desactive',
                'profile_data' => [],
            ]);

            return $user;
        });

        // E-mail puis SMS « consultez votre e-mail » en arrière-plan : le bouton répond aussitôt.
        $this->sendSetupLink($user, $user->matricule, $request->user(), withSms: true);

        ActivityLogService::log($request->user()->id, 'creation_bibliothecaire', $user->name, $user);

        return response()->json([
            'user' => $user->fresh(),
            'mail_sent' => true,
            'message' => "Bibliothécaire créé. Un lien de création du mot de passe a été envoyé à {$user->email}.",
        ], 201);
    }

    /**
     * Renvoi du lien de création du mot de passe à un bibliothécaire qui ne l'a pas encore créé
     * (e-mail non reçu ou lien expiré). Le nouveau lien remplace le précédent.
     */
    public function resendSetupLink(Request $request, User $librarian)
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_unless($librarian->role === 'bibliothecaire', 404);

        if ($librarian->password_set_at !== null) {
            return response()->json(['message' => 'Ce bibliothécaire a déjà créé son mot de passe.'], 422);
        }

        $this->sendSetupLink($librarian, $librarian->matricule, $request->user());

        ActivityLogService::log($request->user()->id, 'renvoi_lien_creation_mot_de_passe', $librarian->name, $librarian);

        return response()->json(['message' => "Le lien de création du mot de passe a été renvoyé à {$librarian->email}."]);
    }

    /**
     * Nouveau lien de création du mot de passe (remplace le précédent), envoyé par e-mail en arrière-plan.
     * Si l'envoi échoue, $admin reçoit une notification « E-mail non envoyé ».
     */
    private function sendSetupLink(User $user, ?string $matricule, User $admin, bool $withSms = false): void
    {
        $token = Str::random(64);
        \Illuminate\Support\Facades\DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($token), 'created_at' => now()]
        );
        $url = rtrim(config('app.url'), '/') . '/reinitialiser-mot-de-passe?token=' . urlencode($token) . '&email=' . urlencode($user->email) . '&type=creation'; // même page que la réinitialisation, avec le vocabulaire « créer »

        $content = [
            'heading' => 'Votre compte Bibliothécaire a été créé',
            'paragraphs' => [
                "Bonjour {$user->name},",
                'Votre compte a été créé par l’administrateur de la Bibliothèque Numérique.',
                'Vous pouvez maintenant créer votre mot de passe.',
            ],
            'details' => [
                'Numéro de compte' => $matricule,
                'Adresse e-mail' => $user->email,
            ],
            'buttonLabel' => 'Créer mon mot de passe',
            'buttonUrl' => $url,
            'note' => 'Ce lien est valable pendant ' . AccountRequest::SETUP_LINK_HOURS . ' heures et ne peut être utilisé qu’une seule fois.',
            'footerNote' => 'Conservez précieusement votre numéro de compte.',
        ];

        $email = $user->email;
        $provisioner = $withSms ? app(AccountProvisioner::class) : null;
        BackgroundMail::send(
            static function () use ($content, $email, $provisioner, $user) {
                Mail::send('emails.notice', $content, fn ($message) => $message
                    ->to($email)
                    ->subject('Votre compte Bibliothèque a été créé par l’administrateur'));
                // Le SMS renvoie vers l'e-mail : seulement s'il est bien parti.
                $provisioner?->sendActivationSms($user);
            },
            $admin,
            "Le lien de création du mot de passe n’a pas pu être envoyé à {$email} (serveur de messagerie injoignable). Utilisez « Renvoyer le lien » sur sa ligne dans Service Numérique.",
            $user
        );
    }
}
