<?php

use Livewire\Component;

return new class extends Component {
    public string $map_tile_template;
    public string $setview;
    public string $zoom;

    public function mount(): void
    {
        // #2194: the tile URL is composed in config/map.php from the shared
        // Gateway (or an explicit TILE_URL_TEMPLATE override). No local default.
        $this->map_tile_template = (string) config('map.tile_url_template');
        $this->setview = '[36.558188, 48.716125]';
        $this->zoom = '8';
    }
};
?>

{{--
    Issue #028 — this component is the ONLY place allowed to create a Leaflet map.
    Ownership lives in Alpine.store('map') instead of window.map, which is never
    cleared and therefore leaked a detached instance across SPA navigation (host
    pages bound their layers to it, then this component replaced it and wiped
    the layers).

    Three placement rules that cost real debugging time, all verified in a browser:

    1. The x-data element must NOT be the component root. Livewire puts wire:id
       on the OUTERMOST element of a component's markup, so an x-data there is
       claimed by Livewire and its init() never runs — the map silently never
       gets created. Hence the extra <div> wrapper.
    2. $refs.map resolves fine ACROSS the wire:ignore boundary (verified), so
       the container can stay inside it and keep its id="map" + class, which the
       E2E map specs assert on.
    3. Every HOST page must pass a stable wire:key to this component
       (<livewire:maps.map wire:key="…-page-map" />). Without one, a structural
       morph (e.g. the unit filter inserting/removing blocks around the map)
       replaces this subtree with a fresh wire:id, so Alpine runs destroy/init
       on the child, the store's identity check fails and the old instance is
       remove()d — while the host's one-shot onReady closures stay bound to the
       dead map. Every addTo then throws appendChild, then a flood of
       "reading 'min'", and no geometry renders (#1221). The key must sit on the
       host tag: a key on this component's own root was measured NOT to help.
       MapHostWireKeyTest keeps every host honest.

    Alpine fires destroy() before init() on SPA navigation, so release() tears
    the old map down before use() builds the new one. The container id and class
    are unchanged — the E2E map specs assert on #map and on clientWidth > 400.

    The init()/destroy() logic lives in resources/js/map-host.js as an
    Alpine.data() component (#1352 CSP-compat): the CSP-safe Alpine build
    rejects method shorthand and function expressions in x-data object
    literals, so the logic cannot live in the template. The template carries
    only x-data="mapHost" plus data attributes for the server config.
--}}
<div>
    <div
        x-data="mapHost"
        data-view="{{ $setview }}"
        data-zoom="{{ $zoom }}"
        data-tile-url="{{ $map_tile_template }}"
    >
        <div wire:ignore>
            <div id="map" x-ref="map" class="h-[80lvh] rounded"></div>
        </div>
    </div>
</div>

@assets
<style nonce="{{ Vite::cspNonce() }}">
    #map {
        z-index: 0;
    }

    .dark .leaflet-layer,
    .dark .leaflet-control-zoom-in,
    .dark .leaflet-control-zoom-out,
    .dark .leaflet-control-attribution {
        filter: invert(100%) hue-rotate(180deg) brightness(100%) contrast(100%);
    }
</style>
@endassets