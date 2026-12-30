<?php

namespace App\Http\Controllers;

class CommercialPageController extends Controller
{
    public function sector(string $sector)
    {
        $content = config('commercial.sectors')[$sector] ?? null;
        abort_unless($content, 404);

        return view('commercial.sector', compact('content', 'sector'));
    }

    public function sitemap()
    {
        $urls = array_map(route(...), ['home', 'legal.terms', 'legal.privacy', 'legal.data']);
        foreach (array_keys(config('commercial.sectors')) as $sector) {
            $urls[] = route('commercial.sector', $sector);
        }

        return response()->view('commercial.sitemap', compact('urls'))
            ->header('Content-Type', 'application/xml; charset=utf-8');
    }
}
