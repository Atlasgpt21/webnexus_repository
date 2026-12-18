<?php
declare(strict_types=1);

/**
 * Render a single-page business website from one of the original designs.
 *
 * @param array{business_name: string, headline: string, introduction: string, services: list<string>, contact_email: string, theme_code?: string} $content
 */
function wn_website_render_business_template(array $content): string
{
    foreach (['business_name', 'headline', 'introduction', 'contact_email'] as $field) {
        if (!isset($content[$field]) || !is_string($content[$field]) || trim($content[$field]) === '') {
            throw new InvalidArgumentException('Missing required website field: ' . $field);
        }
    }

    $theme = $content['theme_code'] ?? 'modern';
    if (!is_string($theme) || !array_key_exists($theme, wn_website_business_themes())) {
        throw new InvalidArgumentException('Invalid website theme.');
    }
    $email = trim($content['contact_email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Invalid website contact email.');
    }
    if (!isset($content['services']) || !is_array($content['services']) || !array_is_list($content['services']) || !$content['services']) {
        throw new InvalidArgumentException('At least one website service is required.');
    }
    foreach ($content['services'] as $service) {
        if (!is_string($service) || trim($service) === '') {
            throw new InvalidArgumentException('Website service names must be non-empty strings.');
        }
    }

    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $name = $escape(trim($content['business_name']));
    $headline = $escape(trim($content['headline']));
    $introduction = nl2br($escape(trim($content['introduction'])), false);
    $emailText = $escape($email);
    $emailLink = $escape('mailto:' . rawurlencode($email));
    $services = '';
    $number = 0;
    foreach ($content['services'] as $service) {
        $number++;
        $services .= '<li><span class="service-number" aria-hidden="true">' . str_pad((string)$number, 2, '0', STR_PAD_LEFT) . '</span><strong>' . $escape(trim($service)) . '</strong><span class="service-arrow" aria-hidden="true">↗</span></li>';
    }

    if ($theme === 'modern') {
        $body = <<<HTML
<header class="site-header"><div class="wrap header-inner"><a class="brand" href="#top">{$name}<span class="brand-dot">.</span></a><nav aria-label="Κύρια πλοήγηση"><a href="#services">Υπηρεσίες</a><a class="nav-cta" href="#contact">Επικοινωνία <span aria-hidden="true">↗</span></a></nav></div></header>
<main id="top">
<section class="modern-hero"><div class="wrap modern-grid"><div class="modern-copy"><p class="eyebrow">{$name}</p><h1>{$headline}</h1><p class="intro">{$introduction}</p><a class="button" href="#contact">Επικοινωνήστε μαζί μας <span aria-hidden="true">↗</span></a></div><div class="modern-art" aria-hidden="true"><div class="art-disc"></div><div class="art-building art-building-one"></div><div class="art-building art-building-two"></div><span class="art-caption">{$name}</span></div></div></section>
<section class="services-section" id="services"><div class="wrap"><div class="section-heading"><div><p class="eyebrow">ΤΙ ΚΑΝΟΥΜΕ</p><h2>Οι υπηρεσίες μας<span class="brand-dot">.</span></h2></div></div><ul class="services">{$services}</ul></div></section>
<section class="contact-section" id="contact"><div class="wrap contact-inner"><div><p class="eyebrow">ΕΠΙΚΟΙΝΩΝΙΑ</p><h2>Ας μιλήσουμε.</h2></div><a class="contact-link" href="{$emailLink}">{$emailText} <span aria-hidden="true">↗</span></a></div></section>
</main><footer><div class="wrap footer-inner"><span>{$name}</span><a href="#top">Πάνω ↑</a></div></footer>
HTML;
    } elseif ($theme === 'classic') {
        $body = <<<HTML
<header class="site-header"><div class="wrap header-inner"><a class="brand" href="#top">{$name}</a><nav aria-label="Κύρια πλοήγηση"><a href="#services">Υπηρεσίες</a><a href="#contact">Επικοινωνία</a></nav></div></header>
<main id="top">
<section class="classic-hero"><div class="wrap classic-grid"><div class="classic-copy"><p class="eyebrow">{$name}</p><h1>{$headline}</h1><div class="classic-rule"></div><p class="intro">{$introduction}</p><a class="text-link" href="#contact">Επικοινωνήστε μαζί μας <span aria-hidden="true">↗</span></a></div><div class="classic-art" aria-hidden="true"><div class="classic-arch"><div class="classic-sun"></div><div class="classic-column"></div></div><span class="classic-mark">✳</span></div></div></section>
<section class="services-section" id="services"><div class="wrap classic-services"><div><p class="eyebrow">ΟΙ ΥΠΗΡΕΣΙΕΣ</p><h2>Τι κάνουμε</h2></div><ul class="services">{$services}</ul></div></section>
<section class="contact-section" id="contact"><div class="wrap contact-inner"><div><p class="eyebrow">ΕΠΙΚΟΙΝΩΝΙΑ</p><h2>Στη διάθεσή σας.</h2></div><a class="contact-link" href="{$emailLink}">{$emailText} <span aria-hidden="true">↗</span></a></div></section>
</main><footer><div class="wrap footer-inner"><span>{$name}</span><a href="#top">Πάνω ↑</a></div></footer>
HTML;
    } else {
        $body = <<<HTML
<header class="site-header"><div class="wrap header-inner"><a class="brand" href="#top">{$name}<span class="brand-dot"> /</span></a><nav aria-label="Κύρια πλοήγηση"><a href="#services">Υπηρεσίες</a><a class="nav-cta" href="#contact">Επικοινωνία ↗</a></nav></div></header>
<main id="top">
<section class="minimal-hero"><div class="wrap"><div class="minimal-top"><p class="eyebrow">{$name} <span aria-hidden="true">/</span> ΙΣΤΟΣΕΛΙΔΑ ΕΠΙΧΕΙΡΗΣΗΣ</p><span class="minimal-symbol" aria-hidden="true">✳</span></div><h1>{$headline}</h1><div class="minimal-bottom"><p class="intro">{$introduction}</p><a class="button" href="#contact">Επικοινωνήστε μαζί μας <span aria-hidden="true">↗</span></a></div></div></section>
<section class="services-section" id="services"><div class="wrap"><div class="section-heading"><div><p class="eyebrow">01 / ΥΠΗΡΕΣΙΕΣ</p><h2>Οι υπηρεσίες μας</h2></div><span class="minimal-section-symbol" aria-hidden="true">↘</span></div><ul class="services">{$services}</ul></div></section>
<section class="contact-section" id="contact"><div class="wrap contact-inner"><div><p class="eyebrow">02 / ΕΠΙΚΟΙΝΩΝΙΑ</p><h2>Ας συνδεθούμε.</h2></div><a class="contact-link" href="{$emailLink}">{$emailText} <span aria-hidden="true">↗</span></a></div></section>
</main><footer><div class="wrap footer-inner"><span>{$name}</span><a href="#top">Πάνω ↑</a></div></footer>
HTML;
    }

    return <<<HTML
<!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$name}</title>
<style>
*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;color:#142d31;background:#f7f8f3;font:16px/1.6 system-ui,-apple-system,'Segoe UI',sans-serif;overflow-wrap:anywhere}a{color:inherit}a:focus-visible{outline:3px solid #368974;outline-offset:4px}.wrap{width:min(1200px,calc(100% - 64px));margin:auto}.site-header{position:relative;z-index:1}.header-inner{min-height:82px;display:flex;align-items:center;justify-content:space-between;gap:24px}.brand{font-weight:800;font-size:1.16rem;letter-spacing:-.04em;text-decoration:none}.brand-dot{color:#8accb0}nav{display:flex;align-items:center;gap:30px;font-size:.86rem;font-weight:650}nav a{text-decoration:none}.nav-cta{padding:11px 17px;border:1px solid currentColor;border-radius:99px}.eyebrow{font-size:.72rem;line-height:1.4;letter-spacing:.15em;font-weight:750;text-transform:uppercase;margin:0 0 18px}.intro{font-size:1.05rem;line-height:1.8;max-width:600px}.button{display:inline-flex;align-items:center;justify-content:space-between;gap:28px;padding:15px 23px;border-radius:99px;text-decoration:none;font-size:.9rem;font-weight:750}h1,h2,p{margin-top:0}h1{font-size:clamp(2.6rem,5.4vw,5.4rem);line-height:1.06;letter-spacing:-.055em;font-weight:650;margin-bottom:26px}h2{font-size:clamp(2rem,3.8vw,3.7rem);line-height:1.1;letter-spacing:-.045em;font-weight:650;margin-bottom:0}.services-section{padding:110px 0}.section-heading{display:flex;justify-content:space-between;gap:24px;align-items:end;margin-bottom:48px}.services{list-style:none;margin:0;padding:0}.service-number{font-size:.72rem;font-weight:700;letter-spacing:.1em;opacity:.65}.service-arrow{font-size:1.2rem}.contact-section{padding:75px 0}.contact-inner{display:flex;align-items:end;justify-content:space-between;gap:32px}.contact-link{font-size:clamp(1rem,2vw,1.4rem);font-weight:650;text-decoration:none;border-bottom:1px solid currentColor;padding-bottom:8px}.footer-inner{padding:25px 0;display:flex;justify-content:space-between;gap:20px;font-size:.8rem}footer a{text-decoration:none}
.theme-modern{background:#f8f9f4}.theme-modern .site-header{background:#f8f9f4}.theme-modern .brand-dot{color:#2c9b76}.modern-hero{padding:25px 0 55px}.modern-grid{display:grid;grid-template-columns:1.04fr .96fr;align-items:center;gap:65px}.modern-copy{padding:45px 0}.theme-modern .eyebrow{color:#488273}.theme-modern .intro{color:#59716e}.theme-modern .button{background:#153f38;color:#fff;margin-top:22px}.modern-art{height:470px;position:relative;overflow:hidden;border-radius:4px 100px 4px 4px;background:linear-gradient(145deg,#c8ded1,#e9e9d7 55%,#a7c7b3)}.art-disc{position:absolute;width:270px;height:270px;top:15%;right:12%;border-radius:50%;background:#eef1de}.art-building{position:absolute;bottom:-5%;background:#5b8876;box-shadow:inset 18px 0 #ffffff17}.art-building-one{width:37%;height:62%;left:13%;transform:skewY(-7deg);background:repeating-linear-gradient(90deg,#6a9582 0 25px,#b7d0bc 26px 30px)}.art-building-two{width:32%;height:79%;right:10%;transform:skewY(8deg);background:repeating-linear-gradient(90deg,#426f60 0 30px,#9fbfaa 31px 35px)}.art-caption{position:absolute;left:25px;bottom:22px;color:white;font-size:.7rem;letter-spacing:.12em;text-transform:uppercase}.theme-modern .services-section{background:#fff}.theme-modern .services{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px}.theme-modern .services li{display:flex;min-height:160px;flex-direction:column;justify-content:space-between;gap:22px;padding:24px;background:#f2f6f1;border-radius:3px}.theme-modern .services li strong{font-size:1.1rem}.theme-modern .service-arrow{align-self:flex-end}.theme-modern .contact-section{background:#dcebe1}.theme-modern footer{background:#153f38;color:#fff}
.theme-classic{background:#f2eee5;color:#38362f;font-family:Georgia,'Times New Roman',serif}.theme-classic .site-header{border-bottom:1px solid #d5ccbd}.theme-classic .brand{font-size:1.25rem;font-weight:500;letter-spacing:-.03em}.theme-classic nav,.theme-classic .eyebrow,.theme-classic .text-link,.theme-classic .service-number,.theme-classic footer{font-family:system-ui,sans-serif}.theme-classic h1,.theme-classic h2{font-weight:400;letter-spacing:-.045em}.theme-classic .eyebrow{color:#8a7355}.classic-hero{padding:65px 0 90px}.classic-grid{display:grid;grid-template-columns:1fr .8fr;align-items:center;gap:80px}.classic-copy{max-width:650px}.classic-rule{width:65px;height:1px;background:#a78e6a;margin:32px 0}.theme-classic .intro{color:#6e685e}.text-link{display:inline-block;text-decoration:none;text-transform:uppercase;letter-spacing:.08em;font-size:.75rem;font-weight:700;border-bottom:1px solid #a68e70;padding-bottom:8px;margin-top:25px}.classic-art{height:470px;position:relative;background:#d9cdb9;padding:30px 35px 0;overflow:hidden}.classic-arch{position:relative;height:100%;overflow:hidden;border-radius:220px 220px 0 0;background:linear-gradient(155deg,#a8b5a2,#dbe0cf 62%,#8d9f89)}.classic-sun{position:absolute;top:15%;left:18%;width:115px;height:115px;background:#efe9d8;border-radius:50%}.classic-column{position:absolute;bottom:0;right:14%;width:38%;height:67%;background:repeating-linear-gradient(90deg,#c7c7b4 0 18px,#e6e1d2 19px 23px);border-radius:100px 100px 0 0}.classic-mark{position:absolute;bottom:20px;left:18px;color:#f5f1e8;font-size:2rem}.theme-classic .services-section{border-top:1px solid #d5ccbd}.classic-services{display:grid;grid-template-columns:1fr 1.3fr;gap:80px}.theme-classic .services li{border-top:1px solid #cfc6b7;display:grid;grid-template-columns:55px 1fr auto;align-items:center;gap:16px;padding:22px 0}.theme-classic .services li:last-child{border-bottom:1px solid #cfc6b7}.theme-classic .services strong{font-size:1.2rem;font-weight:400}.theme-classic .contact-section{background:#dce3d6}.theme-classic footer{background:#313b32;color:#f6f2e9}
.theme-minimal{background:#181b27;color:#f7f6ef}.theme-minimal .site-header{border-bottom:1px solid #ffffff2d}.theme-minimal .brand-dot{color:#c1fa63}.theme-minimal .nav-cta{border-color:#b9f269;color:#c1fa63}.theme-minimal .eyebrow{color:#c1fa63}.minimal-hero{padding:75px 0 95px}.minimal-top{display:flex;justify-content:space-between;align-items:start;gap:20px}.minimal-symbol{font-size:clamp(3rem,9vw,8rem);line-height:1;color:#c1fa63}.theme-minimal h1{font-size:clamp(3rem,8vw,8rem);max-width:1050px;margin:20px 0 45px}.minimal-bottom{display:flex;justify-content:space-between;gap:35px;align-items:end}.theme-minimal .intro{color:#c4c6ce;margin:0}.theme-minimal .button{background:#c1fa63;color:#19201b;white-space:normal}.theme-minimal .services-section{background:#f2f1e9;color:#20232b}.theme-minimal .services-section .eyebrow{color:#5d6871}.minimal-section-symbol{font-size:2.5rem}.theme-minimal .services{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));border-top:1px solid #bcbfb9;border-left:1px solid #bcbfb9}.theme-minimal .services li{display:flex;flex-direction:column;justify-content:space-between;gap:28px;min-height:190px;padding:25px;border-right:1px solid #bcbfb9;border-bottom:1px solid #bcbfb9}.theme-minimal .services li strong{font-size:1.2rem}.theme-minimal .service-arrow{align-self:flex-end}.theme-minimal .contact-section{background:#c1fa63;color:#19201b}.theme-minimal .contact-section .eyebrow{color:#4b613d}.theme-minimal footer{background:#181b27}
@media(max-width:760px){.wrap{width:calc(100% - 36px)}.header-inner{min-height:72px}nav{gap:15px}nav a:first-child{display:none}.modern-grid,.classic-grid,.classic-services{grid-template-columns:1fr;gap:32px}.modern-copy{padding:25px 0}.modern-art,.classic-art{height:300px}.modern-art{border-radius:4px 70px 4px 4px}.classic-hero{padding:55px 0 65px}.classic-art{max-width:460px;width:100%;padding:22px 25px 0}.services-section{padding:70px 0}.section-heading{margin-bottom:32px}.contact-inner,.minimal-bottom{align-items:flex-start;flex-direction:column}.minimal-hero{padding:60px 0 70px}.minimal-symbol{font-size:3rem}.theme-minimal h1{margin-top:35px}.contact-section{padding:55px 0}.theme-minimal .services{grid-template-columns:repeat(auto-fit,minmax(150px,1fr))}}
</style>
</head>
<body class="theme-{$theme}">
{$body}
</body>
</html>
HTML;
}

/** @return array<string,string> */
function wn_website_business_themes(): array
{
    return ['modern' => 'Modern', 'classic' => 'Classic', 'minimal' => 'Minimal'];
}
