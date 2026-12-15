"""Static preview regression checks; requires beautifulsoup4 and playwright.

Uses the supplied live-page snapshot only for the existing header. Content and
styles always come from this checkout. Output files go to /tmp, not the site.
"""
import sys,json,re,base64
from pathlib import Path
from bs4 import BeautifulSoup
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parents[2]
css='\n'.join((root/'web/themes/custom/vihreat_tapahtumat'/f).read_text() for f in ['css/variables.css','css/base.css','css/layout.css','css/header.css','css/components/association-help.css'])
if len(sys.argv) != 3:
 raise SystemExit('Usage: python3 check.py SOURCE_OHJE_HTML AXE_MIN_JS')
source=Path(sys.argv[1]).read_text()
results={}
with sync_playwright() as pw:
 browser=pw.chromium.launch(args=['--no-sandbox'])
 for name,title in [('landing','Tapahtumakalenteri yhdistyksille'),('instructions','Tapahtumakalenterin käyttöohjeet')]:
  soup=BeautifulSoup(source,'html.parser')
  for el in soup.select('script, link[rel="stylesheet"]'):el.decompose()
  for link in soup.select('header a[href="/ohje"]'):link.string='Yhdistyksille'
  for img in soup.select('img.site-logo'):
   img['src']='data:image/png;base64,'+base64.b64encode((root/'web/themes/custom/vihreat_tapahtumat/logo.png').read_bytes()).decode()
  soup.html['lang']='fi';soup.title.string=title;soup.body['class']=(soup.body.get('class',[])+['association-help-page'])
  style=soup.new_tag('style');style.string=css;soup.head.append(style)
  main=soup.select_one('main');main.clear()
  container=soup.new_tag('div',attrs={'class':'layout-container'})
  h=soup.new_tag('h1');h.string=title;container.append(h)
  article=soup.new_tag('article');article.append(BeautifulSoup((root/f'doc/association-help/{name}.html').read_text(),'html.parser'))
  container.append(article);main.append(container)
  preview=root/f'doc/association-help/preview-{name}.html'
  # Previews are testing artifacts, not Drupal body fragments.
  Path('/tmp/'+preview.name).write_text(str(soup))
  page=browser.new_page(viewport={'width':1280,'height':900})
  page.set_content(str(soup),wait_until='domcontentloaded')
  assert page.locator('h1').count()==1
  assert page.locator('.association-landing > section').count()==6 if name=='landing' else True
  page.add_script_tag(path=str(Path(sys.argv[2]).resolve()))
  axe=page.evaluate('''async () => { const r = await axe.run(document.querySelector('main')); return r.violations.map(v=>({id:v.id,impact:v.impact,description:v.description,nodes:v.nodes.map(n=>n.target)})); }''')
  assert not axe,(name,axe)
  checks=[]
  for width,scale in [(1280,1),(320,1),(320,2)]:
   page.set_viewport_size({'width':width,'height':900})
   page.evaluate('(scale)=>document.documentElement.style.fontSize=16*scale+"px"',scale)
   dims=page.evaluate('({width:innerWidth,scroll:document.documentElement.scrollWidth})')
   assert dims['scroll']<=dims['width'],(name,width,scale,dims)
   checks.append({'width':width,'text_scale':scale,'horizontal_overflow':False})
  page.set_viewport_size({'width':1280,'height':900});page.evaluate('document.documentElement.style.fontSize="16px"')
  page.screenshot(path='/tmp/association-'+name+'.png',full_page=True)
  focus=[]
  for _ in range(90):
   page.keyboard.press('Tab')
   item=page.evaluate('''()=>{let e=document.activeElement;return {text:e.textContent.trim().slice(0,100),href:e.getAttribute('href'),outline:getComputedStyle(e).outlineStyle,inMain:!!e.closest('main')}}''')
   if item['inMain'] and item['href']:focus.append(item)
  assert focus and all(i['outline']!='none' for i in focus),focus
  Path('/tmp/association-'+name+'-accessibility.txt').write_text(page.locator('main').aria_snapshot())
  results[name]={'axe_violations':axe,'responsive_checks':checks,'keyboard_links_checked':len(focus)}
  page.close()
  context=browser.new_context(java_script_enabled=False,viewport={'width':320,'height':900})
  p=context.new_page();p.set_content(str(soup));assert p.locator('.association-help h2').count()>0
  assert p.locator('main a[href="/user/register"]').count()>0 if name=='landing' else p.locator('nav[aria-label="Käyttöohjeiden aiheet"]').is_visible()
  for el in p.locator('.association-help section').all():assert el.is_visible()
  assert p.locator('header a[href="/ohje"]').is_visible()
  context.close()
 browser.close()
print(json.dumps(results,ensure_ascii=False,indent=2));Path('/tmp/association-a11y.json').write_text(json.dumps(results,ensure_ascii=False,indent=2))
