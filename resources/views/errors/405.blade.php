@extends('errors.layout')

{{-- Said before the language is known: this address matched no page. --}}
@section('code', '405')
@section('title', 'This is not a page / Ce n\'est pas une page')
@section('message')
<span lang="en">A form is sent to this address; there is nothing to open here, and nothing was changed. Press the Back arrow of the browser to return to the form: what you typed is usually still there.</span>
<br><br>
<span lang="fr">Un formulaire est envoyé à cette adresse ; il n'y a rien à ouvrir ici, et rien n'a été modifié. Appuyez sur la flèche Retour du navigateur pour revenir au formulaire : ce que vous avez saisi y est en général encore.</span>
@endsection
