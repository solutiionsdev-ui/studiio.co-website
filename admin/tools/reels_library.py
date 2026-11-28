"""STUDIIO admin: draw one still of every effect over one of your reels, for the admin's Effects page.

The admin starts it as a reel job ("library") with the package's own Python:

    ~/reels-montage-pro/.venv/bin/python admin/tools/reels_library.py projects/NAME spec.json OUTDIR

spec.json (written by the admin) lists the effects and how many photos each needs, plus the transitions.
It works in a hidden copy of the reel (projects/.studiio-library-<pid>: links to the reel's files, sample
photos), so the reel itself is never changed, and removes that copy at the end. For each effect it applies
a one-beat plan with sample content through the editor's bridge (STUDIIO_APPLY), draws the engine's back,
glass and front layers like engine/preview.py, and puts them over the reel's frame and person mask.
Writes OUTDIR/img/<effect>.jpg (and tr-<transition>.jpg) and OUTDIR/library.json. Progress lines: "12/300 …".
"""
import glob
import json
import os
import shutil
import sys
from datetime import datetime, timezone

proj = os.path.abspath(sys.argv[1])
spec = json.load(open(sys.argv[2], encoding='utf-8'))
out = os.path.abspath(sys.argv[3])
root = os.path.dirname(os.path.dirname(proj))
sys.path.insert(0, os.path.join(root, 'engine'))

from PIL import Image, ImageFilter  # noqa: E402  (installed in the package's .venv)
from playwright.sync_api import sync_playwright  # noqa: E402
from common import FPS, WAIT_IMAGES, ff, load, meta, page_setup  # noqa: E402

# Sample content per effect: what a client reel about content and marketing might say.
# Effects not listed here use the words of the phrase. Photos are added below.
SAMPLES = {
    'askBar': {'say': 'How do I get more leads?'},
    'allowBar': {'say': 'Post the reel at 6 pm'},
    'notifyStack': {'items': ['New lead from Instagram', 'Booking confirmed', 'Payment received']},
    'toggleList': {'items': ['Captions', 'Sound design', 'Colour grade']},
    'checklist': {'items': ['Script', 'Film', 'Edit']},
    'statCard': {'say': 'This month', 'items': ['Reach', 'Saves', 'Leads']},
    'statLines': {'say': 'Results', 'items': ['73% time saved', '2x more leads']},
    'numPair': {'items': ['Before: 2K', 'After: 40K']},
    'sliderBar': {'say': 'Retention', 'number': '87%'},
    'scaleBar': {'say': 'Quality', 'number': '92'},
    'stopwatch': {'say': 'Edit time', 'number': '30'},
    'segmented': {'items': ['Raw', 'Edited']},
    'duoCircles': {'items': ['Problem: no time', 'Solution: one system']},
    'liquidChart': {'say': 'Followers', 'number': '64'},
    'chartCard': {'say': 'Monthly report'},
    'scoreCard': {'say': 'Hook score', 'number': '94'},
    'layers': {'items': ['Footage', 'Captions', 'Effects', 'Sound']},
    'circles': {'items': ['Script', 'Film', 'Edit', 'Post']},
    'timeline': {'items': ['DAY 1: idea', 'DAY 2: shoot', 'DAY 3: post']},
    'cardStack3D': {'items': ['Hook', 'Story', 'Offer']},
    'routeSteps': {'items': ['Raw clip: one take', 'Edit: AI', 'Post: done'], 'number': '30', 'say': 'minutes'},
    'tags': {'items': ['Real estate', 'Fitness', 'Cafes', 'Fashion']},
    'labelPlate': {'say': 'comment', 'items': ['I will send it to you']},
    'folder': {'say': 'Projects'},
    'loader': {'say': 'Rendering your reel…'},
    'chatPill': {'say': 'This changed my content!'},
    'annotPin': {'say': 'look here'},
    'pathRide': {'say': 'new listing'},
    'spendGrid': {'say': 'My AI stack', 'items': ['TOTAL: $162', 'Claude, code: $20', 'ChatGPT, writing: $20', 'CapCut, edit: $8']},
    'chipGrid': {'items': ['Clean transitions', 'Sound design', 'Motion graphics', 'Storytelling']},
    'profileCard': {'say': 'Your Name', 'items': ['@yourbrand', 'Posts: 248', 'Followers: 12.4K', 'Following: 310']},
    'commentBar': {'say': 'GUIDE'},
    'propIn': {'say': 'right', 'number': '55'},
    'title': {'say': 'the one'},
    'bracketWord': {'say': 'not'},
    'ghostWord': {'say': 'CONTENT'},
    'noiseWord': {'say': 'CONTENT'},
    'focusWord': {'say': 'CONTENT'},
    'ribbon': {'say': 'NEW REEL'},
    'ctaWord': {'say': 'GUIDE'},
    'typeLine': {'say': 'one take, one prompt'},
    'behindWord': {'say': 'CONTENT'},
    'walls': {'say': 'EDIT'},
    'wordSwarm': {'say': 'CONTENT'},
    'wordRing': {'items': ['hook', 'story', 'offer', 'cta']},
    'lineBehind': {'say': 'progress'},
    'ring': {'say': 'progress'},
    'photoFan': {'say': 'right'},
    'sideCard': {'items': ['and make every listing pop.']},
    'duoCards': {'items': ['before: random posts', 'after: one system']},
    'titleWall': {'say': 'CONTENT', 'items': ['that sells']},
    'uiWall': {'say': 'projects', 'items': ['2026']},
    'split': {'say': 'Three steps', 'items': ['Script', 'Film', 'Edit']},
    'carouselWide': {'say': 'Our work', 'items': ['One', 'Two', 'Three']},
    'flowNodes': {'items': ['Idea', 'Script', 'Film', 'Post'], 'say': 'Brief'},
    'phaseCards': {'items': ['Film: phone, any room', 'Edit: AI', 'Post: 6 pm']},
    'halfBlur': {'items': ['20% what people see', '80% the work']},
    'mapRoute': {'items': ['Beirut', 'Dubai'], 'say': '2 hours'},
    'dotMap': {'say': 'Where the views come from', 'items': ['Lebanon: 43%', 'UAE: 21%', 'United Kingdom: 12%', 'USA: 9%']},
    'globeTags': {'say': 'Beirut, London', 'items': ['reels', 'ads', 'shoots', 'brands']},
    'wordCards': {'say': 'Pricing', 'items': ['Starter: $500: 4 reels, 1 visit', 'Growth: $1,500: 8 reels, 3 visits', 'Agency: $3,000: everything'], 'number': '2'},
    'news': {'say': 'Studiio opens in Dubai', 'items': ['A new *studio* for brands in the Gulf.', 'Shoots, edits and reels in *one place*.']},
}
PHOTO_ALWAYS = {'news': 1, 'teardown': 1, 'titleWall': 3}   # optional photos that make the still clearer
LATER = {'carouselWide': 1.2, 'split': 1.0, 'typeLine': .8, 'timeline': .5, 'flowNodes': .5, 'circles': .4,
         'routeSteps': .4, 'checklist': .4, 'toggleList': .4, 'phaseCards': .5, 'wordCards': .3}   # effects still building at the usual moment
CANVAS = {'carouselWide'}   # draw photos on a canvas once they have loaded: draw, wait, draw again


def face_bottom(f):
    """The face box bottom the overlay template uses (face() in overlay_template.html)."""
    return f[1] + f[3] + f[3] * .15


def pick_window(p, dur):
    """The beat (or 3 s stretch) with the most room under the face, so effects under the face show."""
    faces = load(p, 'faces_s.json', []) or []
    beats = (load(p, 'beats.json', {}) or {}).get('beats', [])
    wins = [(float(b['a']), min(float(b['b']), float(b['a']) + 4)) for b in beats if float(b['b']) - float(b['a']) >= 2.2]
    if not wins:
        wins = [(a, a + 3.0) for a in [x * 1.0 for x in range(0, max(1, int(dur - 3)) + 1)]]
    def score(w):
        fr = faces[max(0, round(w[0] * FPS)):max(1, round(w[1] * FPS))] if faces else []
        return max((face_bottom(f) for f in fr), default=9e9)
    return min(wins, key=lambda w: (score(w), -(w[1] - w[0])))


def main():
    m = meta(proj)
    tmp = os.path.join(root, 'projects', f'.studiio-library-{os.getpid()}')
    try:
        os.makedirs(os.path.join(tmp, 'photos'))
        for f in ('src', 'masks', 'words2.json', 'faces.json', 'faces_s.json', 'heads.json', 'shots.json', 'project.json', 'beats.json'):
            if os.path.exists(os.path.join(proj, f)):
                os.symlink(os.path.join(proj, f), os.path.join(tmp, f))
        shutil.copy(os.path.join(proj, 'overlay.html'), os.path.join(tmp, 'overlay.html'))
        # Sample photos: the reel's own first, then the package's sample photos.
        own = sorted(g for g in glob.glob(os.path.join(proj, 'photos', '*')) if g.lower().endswith(('.jpg', '.jpeg', '.png', '.webp')))
        bank = sorted(glob.glob(os.path.join(root, 'bank', 'photos', 'agent*.jpg'))) or sorted(glob.glob(os.path.join(root, 'bank', 'photos', '*.jpg')))
        names = []
        for i, src in enumerate((own + bank)[:5]):
            name = f'sample{i + 1}{os.path.splitext(src)[1].lower()}'
            os.symlink(src, os.path.join(tmp, 'photos', name))
            names.append(name)
        cut = os.path.join(root, 'bank', 'gallery', 'me_cut.png')
        if os.path.exists(cut):
            os.symlink(cut, os.path.join(tmp, 'photos', 'cutout.png'))

        a, b = pick_window(proj, m['dur'])
        t = round(a + min(1.6, (b - a) * .6), 3)
        jobs = []   # (still name, beat, time)
        for e in spec['effects']:
            n, need = e['name'], int(e.get('photos', 0))
            f = dict(SAMPLES.get(n, {}))
            k = max(need, PHOTO_ALWAYS.get(n, 0), 4 if need >= 2 else need)
            f['photos'] = ['cutout.png'] if n == 'propIn' and os.path.exists(cut) else names[:k] if k else []
            beat = {'a': a, 'b': b, 'big': '', 'text': '', 'effect': n,
                    'fields': {'say': f.get('say', ''), 'items': f.get('items', []), 'number': f.get('number', ''), 'photos': f['photos']}}
            jobs.append((n, beat, round(min(t + LATER.get(n, 0), b - .35), 3)))
        for tr in spec.get('transitions', []):
            beat = {'a': a + .5, 'b': b, 'big': '', 'text': '', 'effect': '', 'tr': tr, 'fields': {}}
            jobs.append((f'tr-{tr}', beat, round(a + .5 + {'blur': 0, 'flash': .17, 'dark': .12}.get(tr, 0), 3)))

        total = len(jobs) * 4
        done = 0
        shots = os.path.join(tmp, 'pv')
        os.makedirs(shots)
        with sync_playwright() as pw:
            for layer in ('back', 'glass', 'front'):
                br, pg, _ = page_setup(pw, tmp, layer)
                for n, beat, at in jobs:
                    pg.evaluate('d => STUDIIO_APPLY(d)', {'beats': [beat], 'vfx': [], 'cta': {'word': 'GUIDE', 'gift': 'FREE GUIDE'}})
                    pg.evaluate(f'render({at})')
                    pg.evaluate(WAIT_IMAGES)
                    if n in CANVAS:
                        pg.wait_for_timeout(700)
                    pg.evaluate(f'render({at})')
                    pg.screenshot(path=os.path.join(shots, f'{layer}_{n}.png'), omit_background=True)
                    done += 1
                    print(f'{done}/{total} drawing {n}', flush=True)
                br.close()

        os.makedirs(os.path.join(out, 'img'), exist_ok=True)
        frames = {}
        items = {}
        for n, beat, at in jobs:
            fr = min(round(at * FPS), m['frames'] - 1)
            if fr not in frames:
                src = os.path.join(shots, f'src_{fr}.png')
                ff('-ss', f'{fr / FPS:.3f}', '-i', os.path.join(proj, 'src', 'main.mp4'), '-frames:v', '1', src)
                base = Image.open(src).convert('RGBA')
                mask = Image.open(os.path.join(proj, 'masks', f'm_{fr:05d}.png')).convert('L').resize(base.size).filter(ImageFilter.GaussianBlur(1.2))
                frames[fr] = (base, mask, base.filter(ImageFilter.GaussianBlur(28)))
            base, mask, blur = frames[fr]
            back, glass, front = (Image.open(os.path.join(shots, f'{ly}_{n}.png')).convert('RGBA') for ly in ('back', 'glass', 'front'))
            img = Image.composite(base, Image.alpha_composite(base, back), mask)
            img = Image.composite(blur, img, glass.split()[3])
            img = Image.alpha_composite(img.convert('RGBA'), front).convert('RGB')
            img.resize((432, 768), Image.LANCZOS).save(os.path.join(out, 'img', f'{n}.jpg'), quality=84)
            drawn = sum(sum(layer.split()[3].resize((54, 96)).getdata()) for layer in (back, glass, front))
            items[n] = {'drawn': drawn > 255 * 30}
            done += 1
            print(f'{done}/{total} saving {n}', flush=True)
        with open(os.path.join(out, 'library.json'), 'w', encoding='utf-8') as fh:
            json.dump({'slug': os.path.basename(proj), 'made_at': datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
                       'window': [a, b], 't': t, 'items': items}, fh)
        blank = [n for n, v in items.items() if not v['drawn']]
        print(f'effect stills: {len(items)}' + (f' (nothing drawn for: {", ".join(blank)})' if blank else ''))
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


main()
