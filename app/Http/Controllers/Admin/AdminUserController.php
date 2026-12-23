<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class AdminUserController extends Controller
{
    public function index(Request $request): View
    {
        $search = $request->string('q')->toString();

        return view('admin.users.index', [
            'search' => $search,
            'users' => User::query()
                ->withCount('businesses')
                ->when($search, fn (Builder $query): Builder => $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                }))
                ->latest()
                ->paginate(15)
                ->withQueryString(),
        ]);
    }

    public function store(Request $request)
    {
        $request->merge(['email' => is_string($request->input('email')) ? Str::lower(trim($request->input('email'))) : $request->input('email')]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:180', 'unique:users,email'],
        ], ['email.unique' => 'Ya existe una cuenta con ese correo. Búscala en Usuarios.']);

        $user = DB::transaction(function () use ($request, $data): User {
            $user = User::create($data + ['password' => Str::random(64)]);
            $user->forceFill(['assisted_invite_key' => (string) Str::uuid()])->save();
            PlatformAuditLog::record($request, 'assisted_user_created', $user);

            return $user;
        });

        return $this->sendInvitation($user);
    }

    public function resend(Request $request, User $user)
    {
        $user = DB::transaction(function () use ($request, $user): User {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->assisted_invite_key, 409, 'La cuenta ya está activada.');
            $locked->forceFill(['assisted_invite_key' => (string) Str::uuid()])->save();
            PlatformAuditLog::record($request, 'assisted_invitation_renewed', $locked);

            return $locked;
        });

        return $this->sendInvitation($user);
    }

    private function sendInvitation(User $user)
    {
        $url = URL::temporarySignedRoute('assisted-invitation.show', now()->addDays(7), ['key' => $user->assisted_invite_key]);
        $redirect = redirect()->route('admin.users.index', ['q' => $user->email]);
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return $redirect->withErrors(['invitation' => 'La cuenta quedó pendiente. Configura el envío de correo y pulsa Reenviar invitación.']);
        }

        try {
            Mail::raw("Hola {$user->name},\n\nTe invitamos a probar TREBBIA. Abre este enlace en los próximos 7 días para activar tu cuenta y elegir tu contraseña:\n\n{$url}\n\nLa prueba gratuita comienza cuando crees tu negocio. La contratación de una mensualidad se realiza por separado.", function ($message) use ($user): void {
                $message->to($user->email)
                    ->from(config('mail.booking_from.address'), config('mail.booking_from.name'))
                    ->subject('Activa tu cuenta de TREBBIA');
            });
        } catch (Throwable) {
            return $redirect->withErrors(['invitation' => 'La cuenta quedó pendiente. Falló el envío del correo. Pulsa Reenviar invitación para intentarlo de nuevo.']);
        }

        return $redirect->with('status', 'Invitación enviada. La cuenta queda pendiente de activación.');
    }
}
