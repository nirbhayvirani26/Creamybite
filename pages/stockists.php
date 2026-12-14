<?php
// ============================================================
//  Creamy Bite – Find a stockist
//  Visitor enters a postcode; we list the nearest approved trade shops.
//  Plain GET form, so it works without JavaScript and a result can be shared.
// ============================================================
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/stockists.php';

$h     = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$typed = trim((string)($_GET['postcode'] ?? ''));
$res   = $typed !== '' ? cbStockistsNear($pdo, $typed) : null;
$radius = CB_STOCKIST_RADIUS_MILES;
$orderUrl = $h(cbUrl('order'));

$out = '';
if ($res !== null) {
    $pcShown = $h($res['postcode'] ?? $typed);
    switch ($res['status']) {
        case 'invalid':
            $out = '<div class="cbsh-check-out is-info">That does not look like a UK postcode. Try again — for example, HA1 2SP.</div>';
            break;
        case 'unknown':
            $out = "<div class=\"cbsh-check-out is-info\">We could not find {$pcShown}. Please check it and try again.</div>";
            break;
        case 'unavailable':
            $out = '<div class="cbsh-check-out is-info">We could not search just now. Please try again in a moment.</div>';
            break;
        case 'none':
            $out = "<div class=\"cbsh-check-out is-info\">We do not have any shops listed yet. You can still <a href=\"{$orderUrl}\">order online</a>.</div>";
            break;
        default:
            $n = count($res['shops']);
            $out = $res['near']
                ? "<p class=\"cbst-summary\">{$n} shop" . ($n === 1 ? '' : 's') . " within {$radius} miles of <strong>{$pcShown}</strong>, nearest first:</p>"
                : "<div class=\"cbsh-check-out is-no\">No shops within {$radius} miles of {$pcShown} yet. The nearest " . ($n === 1 ? 'is' : 'are') . ":</div>";
            $out .= '<ol class="cbst-list">';
            foreach ($res['shops'] as $s) {
                $miles = $s['miles'] < 0.1 ? 'under 0.1' : number_format($s['miles'], 1);
                $map = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($s['name'] . ' ' . $s['outcode']);
                $out .= '<li class="cbst-shop">'
                      . '<div class="cbst-shop-main"><strong class="cbst-name">' . $h($s['name']) . '</strong>'
                      . '<span class="cbst-area"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> ' . $h($s['area']) . '</span></div>'
                      . '<div class="cbst-shop-side"><span class="cbst-miles">' . $miles . ' miles</span>'
                      . '<a class="cbst-map" href="' . $h($map) . '" target="_blank" rel="noopener" aria-label="Map for ' . $h($s['name']) . ' (opens in a new tab)">Map</a></div>'
                      . '</li>';
            }
            $out .= '</ol><p class="cbst-note">Distances are straight-line, so the drive may be a little longer. '
                  . 'Stock varies by shop — call ahead if you are after a particular flavour.</p>';
    }
}

$formAction = $h(cbUrl('stockists'));
$value = $h($typed);
$policyTitle = 'Find a Stockist';
$policyIntro = 'Enter your postcode to find shops near you that sell Creamy Bite ice cream.';
$policyBody  = <<<HTML
<div class="cbsh-check">
    <h2 class="cbsh-check-h">Where can I buy Creamy Bite?</h2>
    <p class="cbsh-check-p">Put your postcode in and we will show the shops near you that stock us.</p>
    <form class="cbsh-check-form" method="get" action="{$formAction}">
        <label class="cbsh-check-label" for="cbstPc">Your postcode</label>
        <div class="cbsh-check-row">
            <input id="cbstPc" name="postcode" type="text" class="form-control cbsh-check-input"
                   placeholder="HA1 2SP" maxlength="10" required value="{$value}"
                   autocapitalize="characters" spellcheck="false" autocomplete="postal-code">
            <button type="submit" class="btn-primary cbsh-check-btn">Find shops</button>
        </div>
    </form>
    <div class="cbst-results" role="status" aria-live="polite">{$out}</div>
</div>

<h2>Run a shop?</h2>
<p>
    Stock Creamy Bite in your shop with a trade account — wholesale prices and
    delivery to your door. <a href="{$h(cbUrl('trade_register'))}">Apply for a trade account</a>.
</p>
HTML;

require __DIR__ . '/../includes/policy_page.php';
