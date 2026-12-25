{{-- Asks for nothing: no school name, no session, no built files. See App\Support\DatabaseDown. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>EduTrust</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f8fafc; color: #0f172a; font: 16px/1.5 system-ui, "Segoe UI", sans-serif; }
        main { max-width: 34rem; padding: 1.5rem; }
        h1 { font-size: 1.25rem; margin: 0 0 .4rem; }
        p { margin: 0 0 .5rem; color: #475569; }
        section + section { margin-top: 1.5rem; padding-top: 1.5rem; border-top: 1px solid #e2e8f0; }
        a { display: inline-block; margin-top: 1.75rem; padding: .6rem 1.1rem; border-radius: .5rem; background: #1e293b; color: #fff; text-decoration: none; }
    </style>
</head>
<body>
<main>
    <section lang="en">
        <h1>The database is not running</h1>
        <p>EduTrust is here, but MySQL, which holds the school's records, does not answer or does not let it in. The records themselves are not touched. What you were saving just now was not saved.</p>
        @if($typed)<p>Press the Back arrow of the browser: what you typed is usually still there. Keep that page open, and save again when MySQL runs.</p>@endif
        @if($service)
        <p>Restart the school's server and wait two minutes. If this page is still there, do not delete anything and do not start XAMPP: call the person who looks after the computer.</p>
        <p><small>For that person: the Windows service EduTrustDatabase is stopped, or does not let EduTrust in. See services.msc, and the .err file in the data folder of the database.</small></p>
        @else
        <p>On the school's server, open the XAMPP Control Panel and press Start beside MySQL. If it stops again at once, do not delete anything: call the person who looks after the computer.</p>
        @endif
    </section>
    <section lang="fr">
        <h1>La base de données est arrêtée</h1>
        <p>EduTrust fonctionne, mais MySQL, qui garde les données de l'école, ne répond pas ou lui refuse l'accès. Les données ne sont pas touchées. Ce que vous étiez en train d'enregistrer ne l'a pas été.</p>
        @if($typed)<p>Appuyez sur la flèche Retour du navigateur : ce que vous avez saisi y est en général encore. Gardez cette page ouverte et enregistrez de nouveau quand MySQL fonctionne.</p>@endif
        @if($service)
        <p>Redémarrez le serveur de l'école et attendez deux minutes. Si cette page est toujours là, ne supprimez rien et ne démarrez pas XAMPP : appelez la personne qui s'occupe de l'ordinateur.</p>
        <p><small>Pour cette personne : le service Windows EduTrustDatabase est arrêté, ou refuse l'accès à EduTrust. Voir services.msc, et le fichier .err dans le dossier des données de la base.</small></p>
        @else
        <p>Sur le serveur de l'école, ouvrez le panneau de contrôle XAMPP et cliquez sur Start en face de MySQL. S'il s'arrête de nouveau aussitôt, ne supprimez rien : appelez la personne qui s'occupe de l'ordinateur.</p>
        @endif
    </section>
    <a href="{{ $again }}">Try again / Réessayer</a>
</main>
</body>
</html>
