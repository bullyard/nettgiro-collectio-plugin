<?php


include($_SERVER['DOCUMENT_ROOT']."/config/config.php");

$connection = db_connect();

// decrypt token if passed
if ($_REQUEST['token']){
	$token = $_REQUEST['token'];
	extract(EncryptUID::decrypt($_REQUEST['token']));
}

if ($_REQUEST['slug'] && !empty($currentSlug)){
	$currentSlug = $_REQUEST['slug'];
}


if ($_REQUEST['ReqDialog']=="plugin_show_terms"){
    $title = "Aktiver ekstern inkasso med Collectio";
    $benefits = [
        ['check-badge', 'Ingen etableringsavgift', 'Kom i gang uten oppstartskostnad'],
        ['calendar', 'Ingen månedsavgift', 'Ingen faste kostnader'],
        ['envelope', 'Inkassovarsel fra Collectio', 'Collectio tar ikke betalt for varselet'],
        ['banknotes', '8 % provisjon på inkasso', 'Du beholder resten'],
    ];

    $terms = "<style>.popover {z-index: 1050;}</style>
        <div class='partner-terms'>
            <p class='partner-terms__lead'>Collectio AS følger opp ubetalte fakturaer med purring og inkasso for deg, helt til saken er løst.</p>
            <ul class='partner-terms__benefits'>";
    foreach ($benefits as [$icon, $heading, $text]) {
        $terms .= "<li><span class='partner-terms__icon'><i class='hio hio-{$icon}'></i></span><span><strong>{$heading}</strong><small>{$text}</small></span></li>";
    }
    $terms .= "</ul>
            <p class='partner-terms__privacy'>
                <i class='hio hio-shield-check'></i>
                <span>Foretakets kontaktinformasjon deles med Collectio AS når avtalen inngås. Relevant fakturainformasjon deles når du sender inn saker.</span>
            </p>
            <div class='custom-control custom-checkbox partner-terms__consent' id='confirmAccountCreationContainer'>
                <input type='checkbox' class='custom-control-input' name='confirmAccountCreation' id='confirmAccountCreation' value='true'>
                <label class='custom-control-label' for='confirmAccountCreation'>Jeg godtar <a href='/terms#collectio-terms' target='_blank' rel='noopener'>vilkårene</a> og ønsker å opprette en gratis konto hos Collectio AS.</label>
            </div>
        </div>";
    echo json_encode(array("status"=> "ok", "title"=> $title, "html" => $terms, "button"=> "Godta og aktiver"));
    
}else{
	echo json_encode(array("status"=> "failed", "message" => "Kunne ikke hente dialog. Vennlist oppdater siden og prøv igjen."));
}
