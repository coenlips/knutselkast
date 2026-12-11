#!/usr/bin/env python3
"""Zet een Content-Security-Policy in de html-pagina's van de app (wordt gedraaid bij het online zetten).

De browser voert dan alleen scripts uit die van de eigen site komen of precies deze inline scripts zijn
(herkend aan hun sha256-vingerafdruk). Komt er ooit toch iets kwaads in een titel of reactie terecht,
dan wordt het niet uitgevoerd. Ook mag de pagina alleen met de eigen site en de API praten.

Gebruik: python3 tools/csp.py docs/index.html docs/beheer.html
Draai dit NA het invullen van BUILD: de vingerafdruk hoort bij de definitieve tekst van het script.
"""
import base64, hashlib, pathlib, re, sys

for name in sys.argv[1:]:
    p = pathlib.Path(name)
    m = re.search(r"KK_API\s*=\s*'(https?://[^/']+)", (p.parent / 'config.js').read_text())
    if not m:
        sys.exit(f'API-adres niet gevonden in {p.parent / "config.js"}')
    api = m.group(1)
    html = p.read_text(encoding='utf-8')
    if 'Content-Security-Policy' in html:
        sys.exit(f'{p}: heeft al een CSP')
    hashes = []
    for body in re.findall(r'<script>(.*?)</script>', html, flags=re.S):
        h = base64.b64encode(hashlib.sha256(body.encode('utf-8')).digest()).decode()
        hashes.append(f"'sha256-{h}'")
    csp = '; '.join([
        "default-src 'self'",
        "script-src 'self' " + ' '.join(hashes),
        "style-src 'self' 'unsafe-inline'",
        f"img-src 'self' data: blob: {api}",
        f"media-src 'self' data: blob: {api}",
        f"connect-src 'self' data: blob: {api}",
        "font-src 'self'",
        "worker-src 'self'",
        "manifest-src 'self'",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
    ])
    tag = f'<meta http-equiv="Content-Security-Policy" content="{csp}">'
    new = html.replace('<meta charset="utf-8">', '<meta charset="utf-8">\n' + tag, 1)
    if new == html:
        sys.exit(f'{p}: <meta charset="utf-8"> niet gevonden')
    p.write_text(new, encoding='utf-8')
    print(f'{p}: CSP met {len(hashes)} inline script(s)')
