(function(){
  var root=document.getElementById('demo');
  if(!root)return;
  var $=function(s){return root.querySelector(s);},$$=function(s){return Array.prototype.slice.call(root.querySelectorAll(s));};
  var cards=$$('.card'),list=$('.cards'),q=$('#demo-q'),price=$('#demo-price'),out=$('.range-out'),
      stock=$('#demo-stock'),sort=$('#demo-sort'),count=$('.count'),url=$('#demo-url'),chips=$('.chips'),empty=$('.empty');
  var max=+price.max,total=cards.length;
  var state={q:'',cat:[],color:[],price:max,stock:false};
  var facets={cat:$$('[data-facet="cat"] button'),color:$$('[data-facet="color"] button')};

  // One product against every filter except the one named in `skip`: how each
  // facet's counts are worked out, as hooked on facets does on the server.
  function matches(c,skip){
    var d=c.dataset;
    if(skip!=='q'&&state.q&&d.name.indexOf(state.q)<0)return false;
    if(skip!=='cat'&&state.cat.length&&state.cat.indexOf(d.cat)<0)return false;
    if(skip!=='color'&&state.color.length&&state.color.indexOf(d.color)<0)return false;
    if(+d.price>state.price)return false;
    if(state.stock&&d.stock!=='1')return false;
    return true;
  }

  // Pretty URL: discrete facets as name/slug pairs in configured order, values
  // sorted by slug; range and search go in the query tail (docs/pretty-urls.md).
  function prettyUrl(){
    var path='/shop/',tail=[];
    var pairs=[];
    state.cat.slice().sort().forEach(function(v){pairs.push('category/'+v);});
    state.color.slice().sort().forEach(function(v){pairs.push('color/'+v);});
    if(state.stock)pairs.push('in_stock/instock');
    if(pairs.length)path+='filter/'+pairs.join('/')+'/';
    if(state.price<max)tail.push('hof[price][max]='+state.price);
    if(state.q)tail.push('hof[search]='+encodeURIComponent(state.q));
    return path+(tail.length?'?'+tail.join('&'):'');
  }

  function chip(label,clear){
    var b=document.createElement('button');
    b.type='button';b.className='chip';b.textContent=label+' ×';
    b.setAttribute('aria-label','Remove '+label);
    b.addEventListener('click',function(){clear();render();});
    chips.appendChild(b);
  }

  function render(){
    var t0=performance.now();
    var shown=cards.filter(function(c){return matches(c);});
    cards.forEach(function(c){c.hidden=shown.indexOf(c)<0;});

    ['cat','color'].forEach(function(f){
      facets[f].forEach(function(b){
        var v=b.dataset.value,n=cards.filter(function(c){return c.dataset[f]===v&&matches(c,f);}).length;
        var on=state[f].indexOf(v)>=0;
        b.setAttribute('aria-pressed',on?'true':'false');
        b.disabled=!n&&!on;
        var span=b.querySelector('.n');
        if(span)span.textContent=n;
        else b.setAttribute('aria-label',b.dataset.label+', '+n+' products');
      });
    });

    var key=sort.value,ordered=cards.slice().sort(function(a,b){
      if(key==='price-asc')return a.dataset.price-b.dataset.price;
      if(key==='price-desc')return b.dataset.price-a.dataset.price;
      return a.dataset.order-b.dataset.order;
    });
    ordered.forEach(function(c){list.appendChild(c);});

    chips.textContent='';
    state.cat.forEach(function(v){chip(v,function(){state.cat.splice(state.cat.indexOf(v),1);});});
    state.color.forEach(function(v){chip(v,function(){state.color.splice(state.color.indexOf(v),1);});});
    if(state.price<max)chip('up to $'+state.price,function(){state.price=max;price.value=max;});
    if(state.stock)chip('in stock',function(){state.stock=false;stock.checked=false;});
    if(state.q)chip('“'+state.q+'”',function(){state.q='';q.value='';});
    chips.hidden=!chips.childNodes.length;

    out.textContent='Up to $'+state.price;
    price.style.setProperty('--fill',((state.price-price.min)/(max-price.min)*100)+'%');
    url.textContent=prettyUrl();
    empty.hidden=shown.length>0;
    var ms=performance.now()-t0;
    count.textContent=shown.length+' of '+total+' products · '+(ms<0.1?'<0.1':ms.toFixed(1))+' ms';
  }

  ['cat','color'].forEach(function(f){
    facets[f].forEach(function(b){
      b.addEventListener('click',function(){
        var v=b.dataset.value,i=state[f].indexOf(v);
        if(i>=0)state[f].splice(i,1);else state[f].push(v);
        render();
      });
    });
  });
  q.addEventListener('input',function(){state.q=q.value.trim().toLowerCase();render();});
  price.addEventListener('input',function(){state.price=+price.value;render();});
  stock.addEventListener('change',function(){state.stock=stock.checked;render();});
  sort.addEventListener('change',render);
  root.querySelector('[data-clear]').addEventListener('click',function(){
    state={q:'',cat:[],color:[],price:max,stock:false};
    q.value='';price.value=max;stock.checked=false;render();
  });
  render();
})();
