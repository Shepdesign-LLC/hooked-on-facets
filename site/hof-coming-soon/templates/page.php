<?php
/**
 * The stand-in homepage. Self-contained: inline CSS and JS, no external requests.
 * Expects $endpoint_url (the REST subscribe route), $home_url, $privacy_url,
 * $assets_url and $assets_dir. Images are files in assets/, served from this site.
 */
defined( 'ABSPATH' ) || exit;
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, follow">
<title>hooked on facets — filtering, finally fun.</title>
<meta name="description" content="Faceted search and filters for WooCommerce stores: live counts, crawlable filter URLs and sub-50ms queries on 100k+ products. Try the live demo and join the beta.">
<style>
<?php readfile( __DIR__ . '/partials/base.css' ); ?>
.grid{display:grid;gap:14px;grid-template-columns:repeat(12,1fr);grid-auto-rows:minmax(120px,auto)}
.tile{background:var(--cream);border-radius:var(--r-lg);padding:clamp(22px,3vw,36px);border:1px solid var(--ink-200)}
.hero{grid-column:span 8;grid-row:span 2;display:flex;flex-direction:column;justify-content:center}
.eyebrow{font-family:var(--mono);font-size:12px;font-weight:500;color:var(--coral);letter-spacing:.14em;text-transform:uppercase;margin-bottom:16px}
h1{font-size:clamp(44px,7vw,76px);font-weight:500;letter-spacing:-.035em;line-height:.98;margin-bottom:20px}
.sub{font-size:18px;line-height:1.55;color:var(--ink-700);max-width:540px}
.signup{grid-column:span 4;grid-row:span 2;background:var(--purple);color:var(--purple-50);border-color:var(--purple-700);display:flex;flex-direction:column;justify-content:center}
.signup h2{font-size:24px;font-weight:500;letter-spacing:-.02em;margin-bottom:8px;color:#fff}
.signup p{font-size:14px;line-height:1.5;color:var(--purple-200);margin-bottom:20px}
form{display:flex;flex-direction:column;gap:14px}
.field{display:flex;flex-direction:column;gap:6px}
label{font-size:12px;font-weight:500;color:var(--purple-200);letter-spacing:.02em}
label small{font-weight:400;opacity:.8}
input[type=email],input[type=text].in{font:inherit;font-size:15px;padding:12px 14px;border-radius:var(--r-md);border:1px solid var(--purple-400);background:#fff;color:var(--ink);width:100%}
input[type=email]:focus,input[type=text].in:focus{outline:2px solid var(--coral);outline-offset:2px}
.hp{position:absolute;left:-9999px;height:0;overflow:hidden}
button{font:inherit;font-size:15px;font-weight:500;padding:13px 18px;border:0;border-radius:var(--r-md);background:var(--coral);color:#fff;cursor:pointer}
button:hover{filter:brightness(1.07)}button[disabled]{opacity:.6;cursor:wait}
.msg{font-size:13px;min-height:1.4em;color:var(--purple-200)}.msg.err{color:#FAD0C2}.msg.ok{color:#fff;font-weight:500}
.fine{font-family:var(--mono);font-size:11px;line-height:1.6;color:var(--purple-200);margin-top:12px}
.fine a{color:#fff;text-decoration:underline;text-underline-offset:3px}
.feat{grid-column:span 4}
.feat b{display:block;font-family:var(--mono);font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:var(--purple);margin-bottom:10px}
.feat h3{font-size:20px;font-weight:500;letter-spacing:-.015em;margin-bottom:6px}
.feat p{font-size:14px;line-height:1.5;color:var(--ink-700)}
.builders{grid-column:span 12;display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:var(--white)}
.builders .k{font-family:var(--mono);font-size:11px;color:var(--ink-500);text-transform:uppercase;letter-spacing:.1em;margin-right:6px}
.pill{font-size:12px;color:var(--ink-700);padding:5px 12px;border:1px solid var(--ink-200);border-radius:var(--r-pill);background:var(--cream)}
.tile{min-width:0}
.cta{display:inline-flex;align-items:center;gap:8px;margin-top:26px;width:max-content;font-size:15px;font-weight:500;color:var(--purple);text-decoration:none;border-bottom:1px solid var(--purple-400);padding-bottom:2px}
.cta:hover{color:var(--purple-700);border-color:var(--purple-700)}
.wide{grid-column:span 12}
h2.sec{font-size:clamp(24px,3vw,32px);font-weight:500;letter-spacing:-.02em;line-height:1.15;margin-bottom:10px}
.lede{font-size:16px;line-height:1.6;color:var(--ink-700);max-width:640px}
.demo{background:var(--white)}
.shop{display:grid;grid-template-columns:230px minmax(0,1fr);gap:28px;margin-top:28px}
.facets{display:flex;flex-direction:column;gap:22px}
.facet{border:0;min-width:0}
.facet-label{display:block;font-family:var(--mono);font-size:11px;font-weight:500;letter-spacing:.1em;text-transform:uppercase;color:var(--ink-500);margin-bottom:10px;padding:0}
.demo .in{font:inherit;font-size:14px;padding:10px 12px;border-radius:var(--r-md);border:1px solid var(--ink-200);background:var(--cream);color:var(--ink);width:100%}
.btns{display:flex;flex-wrap:wrap;gap:6px}
.fbtn{font:inherit;font-size:13px;font-weight:500;display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border:1px solid var(--purple);border-radius:var(--r-pill);background:var(--white);color:var(--purple);cursor:pointer}
.fbtn .n{font-size:11px;padding:0 6px;border-radius:var(--r-pill);background:var(--purple-50);color:var(--purple-700);font-variant-numeric:tabular-nums}
.fbtn[aria-pressed=true]{background:var(--purple);color:#fff}
.fbtn[aria-pressed=true] .n{background:rgba(255,255,255,.2);color:#fff}
.fbtn:disabled{opacity:.45;border-style:dashed;cursor:not-allowed}
.swatches{display:flex;flex-wrap:wrap;gap:8px}
.sw{width:28px;height:28px;padding:0;border-radius:50%;border:1px solid var(--ink-200);background:var(--c);cursor:pointer;box-shadow:0 0 0 2px var(--white)}
.sw[aria-pressed=true]{box-shadow:0 0 0 2px var(--white),0 0 0 4px var(--purple)}
.sw:disabled{opacity:.3;cursor:not-allowed}
input[type=range]{-webkit-appearance:none;appearance:none;width:100%;height:20px;background:transparent;cursor:pointer}
input[type=range]::-webkit-slider-runnable-track{height:6px;border-radius:var(--r-pill);background:linear-gradient(var(--purple),var(--purple)) 0/var(--fill,100%) 100% no-repeat,var(--purple-50)}
input[type=range]::-moz-range-track{height:6px;border-radius:var(--r-pill);background:var(--purple-50)}
input[type=range]::-moz-range-progress{height:6px;border-radius:var(--r-pill);background:var(--purple)}
input[type=range]::-webkit-slider-thumb{-webkit-appearance:none;width:20px;height:20px;margin-top:-7px;border-radius:50%;background:var(--white);border:2px solid var(--purple);box-shadow:0 1px 3px rgba(28,27,25,.18)}
input[type=range]::-moz-range-thumb{width:16px;height:16px;border-radius:50%;background:var(--white);border:2px solid var(--purple);box-shadow:0 1px 3px rgba(28,27,25,.18)}
input[type=range]:focus-visible{outline:2px solid var(--purple);outline-offset:4px;border-radius:var(--r-pill)}
.range-out{display:block;margin-top:6px;font-family:var(--mono);font-size:12px;color:var(--ink-700)}
.toggle{display:flex;align-items:center;gap:10px;font-size:14px;color:var(--ink);cursor:pointer}
.toggle input{-webkit-appearance:none;appearance:none;position:relative;flex-shrink:0;width:40px;height:24px;margin:0;border-radius:var(--r-pill);background:var(--ink-200);cursor:pointer;transition:background-color .16s ease}
.toggle input::before{content:"";position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:var(--white);box-shadow:0 1px 2px rgba(28,27,25,.2);transition:transform .18s cubic-bezier(.3,1.4,.6,1)}
.toggle input:checked{background:var(--purple)}
.toggle input:checked::before{transform:translateX(16px)}
.toggle input:focus-visible{outline:2px solid var(--purple);outline-offset:2px}
@media (prefers-reduced-motion:reduce){.toggle input,.toggle input::before{transition:none}}
.bar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between}
.count{font-family:var(--mono);font-size:12px;color:var(--ink-700);font-variant-numeric:tabular-nums}
.sort select{-webkit-appearance:none;appearance:none;font:inherit;font-size:13px;padding:7px 34px 7px 12px;border-radius:var(--r-pill);border:1px solid var(--ink-200);background:var(--white) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12'%3E%3Cpath d='M3 4.5 6 7.5l3-3' fill='none' stroke='%2362615C' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") no-repeat right 12px center/12px;color:var(--ink);cursor:pointer}
.sort select:hover{border-color:var(--purple-400)}
.sort select:focus-visible{outline:2px solid var(--purple);outline-offset:2px}
.url{display:flex;gap:2px;margin-top:10px;padding:8px 12px;border-radius:var(--r-md);background:var(--cream);border:1px solid var(--ink-200);font-family:var(--mono);font-size:12px;color:var(--ink-500);overflow-x:auto;white-space:nowrap}
.url code{color:var(--purple-700);font-family:inherit}
.chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}
.chips[hidden]{display:none}
.chip{font:inherit;font-size:12px;padding:4px 10px;border:1px solid var(--ink-200);border-radius:var(--r-pill);background:var(--cream);color:var(--ink-700);cursor:pointer}
.chip:hover{border-color:var(--purple-400);color:var(--purple)}
.cards{list-style:none;display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:14px;margin-top:16px}
.card{position:relative;border:1px solid var(--ink-200);border-radius:var(--r-md);overflow:hidden;background:var(--white)}
.card[hidden]{display:none}
.card img,.ph{display:block;width:100%;aspect-ratio:1;object-fit:cover;background:var(--cream)}
.ph{display:flex;align-items:center;justify-content:center;background:linear-gradient(150deg,color-mix(in srgb,var(--c) 70%,#fff),var(--c));font-family:var(--mono);font-size:11px;letter-spacing:.14em;text-transform:uppercase}
.ph::after{content:attr(data-label);background:rgba(255,255,255,.88);color:var(--ink);padding:4px 10px;border-radius:var(--r-pill)}
.badge{position:absolute;top:10px;left:10px;font-family:var(--mono);font-size:10px;font-weight:500;letter-spacing:.08em;text-transform:uppercase;padding:3px 8px;border-radius:var(--r-pill)}
.badge.sale{background:var(--coral);color:#fff}
.badge.out{background:var(--dark);color:#fff}
.card-body{padding:12px 14px 14px}
.card h3{font-size:15px;font-weight:500;letter-spacing:-.01em;margin-bottom:4px}
.meta{font-family:var(--mono);font-size:11px;color:var(--ink-500);margin-bottom:8px}
.price{font-size:14px;font-weight:500;font-variant-numeric:tabular-nums}
.price s{color:var(--ink-500);font-weight:400;margin-right:4px}
.price ins{text-decoration:none;color:var(--coral)}
.empty{margin-top:16px;padding:24px;text-align:center;border:1px dashed var(--ink-200);border-radius:var(--r-md);font-size:14px;color:var(--ink-700)}
.linkbtn{font:inherit;padding:0;border:0;background:none;color:var(--purple);text-decoration:underline;text-underline-offset:3px;cursor:pointer}
.note{margin-top:22px;font-family:var(--mono);font-size:11px;line-height:1.6;color:var(--ink-500)}
.vh{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.demo button:focus-visible,.demo input:focus-visible,.demo select:focus-visible,.cta:focus-visible{outline:2px solid var(--coral);outline-offset:2px}
.shot{grid-column:span 6;display:flex;flex-direction:column;gap:14px}
.shot img{width:100%;height:auto;border-radius:var(--r-md);border:1px solid var(--ink-200);background:var(--white)}
.shot figcaption h3{font-size:18px;font-weight:500;letter-spacing:-.015em;margin-bottom:4px}
.shot figcaption p{font-size:14px;line-height:1.5;color:var(--ink-700)}
.pro{grid-column:span 12;display:flex;flex-wrap:wrap;gap:20px 32px;align-items:center;justify-content:space-between;background:var(--white)}
.pro .lede{margin-bottom:0}
.pro .buy{display:flex;align-items:center;gap:16px;flex-wrap:wrap}
.pro .amount{font-size:15px;font-weight:500;font-variant-numeric:tabular-nums}
.btn{display:inline-block;font-size:15px;font-weight:500;padding:13px 18px;border-radius:var(--r-md);background:var(--coral);color:#fff;text-decoration:none}
.btn:hover{background:var(--purple)}
.btn:focus-visible{outline:2px solid var(--coral);outline-offset:2px}
.closing{grid-column:span 12;display:flex;flex-wrap:wrap;gap:16px;align-items:center;justify-content:space-between}
.closing .cta{margin-top:0}
.feat code{font-family:var(--mono);font-size:.88em;background:var(--white);border:1px solid var(--ink-200);border-radius:4px;padding:1px 5px}
@media(max-width:860px){.grid{grid-template-columns:minmax(0,1fr)}.hero,.signup,.feat,.builders,.wide,.shot,.pro,.closing{grid-column:auto;grid-row:auto}.shop{grid-template-columns:minmax(0,1fr)}}
</style>
</head>
<body>
<main class="wrap">
<?php require __DIR__ . '/partials/nav.php'; ?>

  <div class="grid">
    <section class="tile hero">
      <p class="eyebrow">Filters for WooCommerce</p>
      <h1>Filtering,<br>finally fun.</h1>
      <p class="sub">Faceted search and filters for WooCommerce stores. Auto-hooks your shop and any builder, indexes 100k+ products in milliseconds and designs itself into your theme.</p>
      <a class="cta" href="#demo">Try the live demo <span aria-hidden="true">↓</span></a>
    </section>

    <section class="tile signup" aria-labelledby="join">
      <h2 id="join">Get hooked early</h2>
      <p>Join the beta. One email when it opens, nothing else.</p>
      <form id="hof-soon-form" method="post" action="<?php echo esc_url( $endpoint_url ); ?>" novalidate>
        <div class="field">
          <label for="hof-name">First name <small>(optional)</small></label>
          <input id="hof-name" class="in" type="text" name="first_name" placeholder="Ada" autocomplete="given-name" maxlength="60">
        </div>
        <div class="field">
          <label for="hof-email">Email</label>
          <input id="hof-email" type="email" name="email" placeholder="you@yourstore.com" autocomplete="email" required>
        </div>
        <input class="hp" type="text" name="company" tabindex="-1" autocomplete="off" aria-hidden="true">
        <button type="submit">Join the beta</button>
        <div class="msg" role="status" aria-live="polite"></div>
      </form>
      <p class="fine">No spam. Unsubscribe anytime. <a href="<?php echo esc_url( $privacy_url ); ?>">How we use your email</a>.</p>
    </section>

<?php require __DIR__ . '/partials/demo.php'; ?>

    <section class="tile wide" aria-labelledby="why">
      <p class="eyebrow">Built for WooCommerce</p>
      <h2 class="sec" id="why">Everything your shop already knows becomes a filter</h2>
      <p class="lede">Categories, attributes, price and stock come straight from WooCommerce. No re-entering data, no template edits.</p>
    </section>
    <section class="tile feat"><b>Speed</b><h3>Sub-50ms queries</h3><p>A purpose-built index, so filters answer before you notice, even on 100k+ products.</p></section>
    <section class="tile feat"><b>Attributes</b><h3>Brand, size, colour, price</h3><p>Product attributes, categories, price and stock status are picked up as filter sources. Colour attributes can show as swatches.</p></section>
    <section class="tile feat"><b>Counts</b><h3>Live counts, no dead ends</h3><p>Every value shows how many products it leaves. Ones that would empty the page are dimmed, or hidden if you prefer.</p></section>
    <section class="tile feat"><b>SEO</b><h3>Filter pages Google can crawl</h3><p>Turn <code>?hof[color]=blue</code> into <code>/shop/filter/color/blue/</code>, with canonical URLs and redirects handled for you.</p></section>
    <section class="tile feat"><b>Fit</b><h3>Designs itself into your theme</h3><p>Brand tokens in, matching facets out. Pills, swatches and lists all read your colours. No CSS fights.</p></section>
    <section class="tile feat"><b>Reach</b><h3>Auto-hooks your builder</h3><p>Drop in and it finds your shop loop, in WooCommerce templates or your page builder. No shortcode archaeology.</p></section>

    <figure class="tile shot">
      <img src="<?php echo esc_url( $assets_url . 'screens/editor.webp' ); ?>" alt="The hooked on facets facet editor: a product category facet with its source, type options and a live preview of 36 products" width="1400" height="971" loading="lazy" decoding="async">
      <figcaption><h3>Build a facet in a minute</h3><p>Pick what it applies to, then its source and type. The preview runs against your real products before you save.</p></figcaption>
    </figure>
    <figure class="tile shot">
      <img src="<?php echo esc_url( $assets_url . 'screens/dashboard.webp' ); ?>" alt="The hooked on facets dashboard: query times, products indexed, most-used facets and filters that find nothing" width="1400" height="971" loading="lazy" decoding="async">
      <figcaption><h3>See what shoppers filter by</h3><p>Query times, the most-used facets, and the filter combinations that find nothing, so you know what to stock.</p></figcaption>
    </figure>

    <section class="tile builders" aria-label="Works with">
      <span class="k">Auto-hooks</span>
      <span class="pill">Bricks</span><span class="pill">Elementor</span><span class="pill">Breakdance</span>
      <span class="pill">Oxygen</span><span class="pill">Gutenberg</span><span class="pill">WooCommerce</span>
    </section>

<?php if ( '' !== ( $pro_buy_url ?? '' ) ) : ?>
    <section class="tile pro" id="pro" aria-labelledby="pro-title">
      <div>
        <p class="eyebrow">Hooked on Facets Pro</p>
        <h2 class="sec" id="pro-title">Want the signature facets?</h2>
        <p class="lede">Ask, Visual DNA, the swipe deck, spin-the-wheel, the intersection matrix and the saved comparison bin, in one add-on. Your license key arrives at checkout and unlocks updates.</p>
      </div>
      <div class="buy">
<?php if ( '' !== ( $pro_price ?? '' ) ) : ?>
        <span class="amount"><?php echo esc_html( $pro_price ); ?></span>
<?php endif; ?>
        <a class="btn" href="<?php echo esc_url( $pro_buy_url ); ?>">Buy Pro</a>
      </div>
    </section>
<?php endif; ?>

    <section class="tile closing" aria-labelledby="ready">
      <h2 class="sec" id="ready">Ready to make your shop easier to browse?</h2>
      <a class="cta" href="#join">Join the beta <span aria-hidden="true">↑</span></a>
    </section>
  </div>

<?php require __DIR__ . '/partials/footer.php'; ?>
</main>
<script>
(function(){
  var f=document.getElementById('hof-soon-form'),m=f.querySelector('.msg'),b=f.querySelector('button');
  f.addEventListener('submit',function(e){
    e.preventDefault();
    var email=f.elements.email.value.trim();
    if(!/^\S+@\S+\.\S+$/.test(email)){m.className='msg err';m.textContent="That email doesn't look right.";return;}
    b.disabled=true;m.className='msg';m.textContent='Hooking you in…';
    var data=new URLSearchParams(new FormData(f));
    fetch(f.action,{method:'POST',headers:{'Accept':'application/json'},body:data})
      .then(function(r){return r.json().then(function(j){return{ok:r.ok&&j.ok,j:j};});})
      .then(function(x){
        if(x.ok){f.reset();m.className='msg ok';m.textContent="You're in. Watch your inbox.";}
        else{m.className='msg err';m.textContent=(x.j&&x.j.message)||'Something broke. Try again.';b.disabled=false;}
      })
      .catch(function(){m.className='msg err';m.textContent='Network hiccup. Try again.';b.disabled=false;});
  });
})();
</script>
<script>
<?php readfile( __DIR__ . '/partials/demo.js' ); ?>
</script>
</body>
</html>
