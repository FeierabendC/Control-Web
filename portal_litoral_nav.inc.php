<?php
/**
 * Header Litoral (tarjeta).
 * Estilos: assets/portal_litoral_nav.css
 */
function portal_litoral_nav($titulo)
{
    $titulo = trim((string)$titulo);
    ?>
<div class="hero-wrap">
<header class="hero">
  <div class="hero-circuit" aria-hidden="true">
    <svg viewBox="0 0 900 260" preserveAspectRatio="xMidYMid slice" focusable="false">
      <path class="trace" d="M-20 48 H160 V120 H320 V70 H480 V150 H640 V95 H920"/>
      <path class="trace" d="M-10 210 H140 V150 H280 V200 H430 V130 H590 V180 H760 V110 H920"/>
      <path class="trace" d="M80 -10 V70 H210 V180 H360 V90 H520 V210 H690 V60 H820 V270"/>
      <path class="trace" d="M520 -10 V50 H610 V140 H740 V80 H860"/>
      <path class="signal s1" d="M-20 48 H160 V120 H320 V70 H480 V150 H640 V95 H920"/>
      <path class="signal s2" d="M-10 210 H140 V150 H280 V200 H430 V130 H590 V180 H760 V110 H920"/>
      <path class="signal s3" d="M80 -10 V70 H210 V180 H360 V90 H520 V210 H690 V60 H820 V270"/>
      <circle class="node" cx="160" cy="48" r="3.2"/>
      <circle class="node" cx="320" cy="120" r="3.2"/>
      <circle class="node" cx="480" cy="70" r="3.2"/>
      <circle class="node" cx="640" cy="150" r="3.2"/>
      <circle class="node" cx="280" cy="200" r="3.2"/>
      <circle class="node" cx="590" cy="130" r="3.2"/>
      <circle class="node" cx="210" cy="70" r="3.2"/>
      <circle class="node" cx="520" cy="90" r="3.2"/>
      <circle class="node" cx="740" cy="80" r="3.2"/>
    </svg>
  </div>
  <div class="hero-orb a" aria-hidden="true"></div>
  <div class="hero-orb b" aria-hidden="true"></div>
  <div class="hero-orb c" aria-hidden="true"></div>
  <div class="hero-pulse p1" aria-hidden="true"></div>
  <div class="hero-pulse p2" aria-hidden="true"></div>
  <div class="hero-pulse p3" aria-hidden="true"></div>
  <div class="hero-glow" aria-hidden="true"></div>
  <div class="hero-inner">
    <div class="hero-text">
      <h1 data-title="<?= h($titulo) ?>"><span><?= h($titulo) ?></span></h1>
    </div>
    <img class="brand-logo" src="assets/barrios-logo-2026-blanco.png?v=6" alt="Barrios Computación" width="420" height="140">
  </div>
</header>
</div>
    <?php
}
