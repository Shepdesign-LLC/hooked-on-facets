# Facet Type: Swipe Deck

A stacked deck of swipeable cards — one term per card — that feels native on touch and works with the keyboard on desktop. Built for stores where the *vibe* of a category matters more than ticking ten checkboxes.

## what it is

A finite stack of cards, one card per term, with a primary action (swipe right / arrow right / "yes") and a secondary action (swipe left / arrow left / "no"). The deck commits all "yes" selections to the URL as a single multi-select facet value.

It's not a gimmick — it's a real facet. URL state, AJAX refetch, count badges, the lot.

## when to use it

- Lifestyle filters: "show me the vibe" — colors, moods, styles
- Onboarding a shopper who doesn't know what they want yet
- Mobile-first stores where every vertical pixel matters
- Categories small enough to fan out as cards (under ~30 terms)

## when not to use it

- Long term lists → use [Checkbox](Facet-Type-Checkbox) or [Dropdown](Facet-Type-Dropdown)
- Single-select needed → use [Radio](Facet-Type-Radio)
- Numeric ranges → use [Range](Facet-Type-Range-Slider)
- Visual *only* matters → use [Color Swatch](Facet-Type-Color-Swatch) — swatches are denser

## configuration

The shipping display slug is `swiper`. (The brand name is *swipe deck* — the slug is historical.)

```json
{
  "name": "vibe",
  "kind": "taxonomy",
  "source": "product_cat",
  "display": "swiper",
  "label": "Pick your vibe",
  "settings": {
    "variant": "Swipe",
    "cardSize": "Medium",
    "deckDepth": 4,
    "animation": "Spring",
    "match": "any"
  }
}
```

### options

| Field | Values | Default | What |
|---|---|---|---|
| `settings.variant` | `"Card"` \| `"Grid"` \| `"Swipe"` | `"Card"` | `Card` is the deck, `Swipe` tilts its top card, `Grid` lays all cards out side by side |
| `settings.cardSize` | `"Small"` \| `"Medium"` \| `"Large"` | `"Medium"` | Card footprint |
| `settings.deckDepth` | int 1–10 | `3` | How many cards show in the stack, the top one included |
| `settings.animation` | `"Spring"` \| `"Linear"` | `"Spring"` | How a card moves: `Spring` starts and lands softly, `Linear` keeps one speed |
| `settings.match` | `"any"` \| `"all"` | `"any"` | `any` = OR within the facet (match any selected term); `all` = AND (item must carry every selected term) |

You can set the first four in the admin too. Open **Hooked on Facets → Playground**, change them next to a
preview with sample cards, then save one facet or publish every change at once. The Playground lists the Swipe
Deck facets you have saved. `Grid` has no deck, so depth and animation are hidden there.

## interaction model

| Input | Action |
|---|---|
| Swipe right / `→` / tap ✓ | Include term in filter, right away |
| Swipe left / `←` / tap ✗ | Skip term |
| **Restart**, at the end of the deck | Bring all cards back and take out every choice |

Selections are one filter with several values, like a multi-select checkbox facet: the deck is the *UI*, not the storage shape.

## URL state

```text
?hof[vibe][0]=cozy&hof[vibe][1]=bold
```

One numbered entry for each term, with its slug. Identical wire format to checkbox/swatch facets, so deep links survive a display-type change.

## visual customization

The deck respects the site's existing typography and CSS variables:

```css
.hof-facet-swiper {
  --hof-swiper-card-w: 240px;     /* also set by the cardSize setting */
  --hof-swiper-card-h: 300px;
  --hof-swiper-card-bg: #EEEDFE;
  --hof-swiper-back-offset: 8px;  /* gap between stacked cards */
}
```

Card art is the same color and image that [Color Swatch](Facet-Type-Color-Swatch) uses. You set them where you add or edit a term: WooCommerce attributes always have the two fields, and categories, tags and other taxonomies have them after you save a deck that reads them. You can also set them in code:

```php
update_term_meta( $term_id, '_hof_swatch_image', $attachment_id );
update_term_meta( $term_id, '_hof_swatch_color', '#D85A30' );
```

When neither is set, the deck falls back to a typographic card with a generated initial glyph.

## see also

- [Color Swatch](Facet-Type-Color-Swatch) — denser visual alternative
- [Checkbox](Facet-Type-Checkbox) — same data shape, different UI
- [[Brand Voice|Brand-Voice]] — why the brand calls it *swipe deck*, not anything else
