import geometry from './mapGeometry.json';

export { geometry };

const aliases = {
    'ЯНАО': 'Ямало-Ненецкий автономный округ',
    'ХМАО-Югра': 'Ханты-Мансийский автономный округ — Югра',
    'Респ. Саха (Якутия)': 'Якутия',
    'Респ. Марий Эл': 'Марий Эл',
    'Респ. Мордовия': 'Мордовия',
};
const shapes = new Map();

function inside([x, y], ring) {
    let result = false;
    for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
        const [ax, ay] = ring[i], [bx, by] = ring[j];
        if ((ay > y) !== (by > y) && x < (bx - ax) * (y - ay) / (by - ay) + ax) result = !result;
    }
    return result;
}

function polygon(points) {
    let area = 0, cx = 0, cy = 0;
    for (let i = 0; i < points.length; i++) {
        const [x,y] = points[i], [nx,ny] = points[(i+1) % points.length];
        const cross = x*ny - nx*y;
        area += cross;
        cx += (x+nx)*cross;
        cy += (y+ny)*cross;
    }
    return {points, area: Math.abs(area), center: area ? [cx/(3*area), cy/(3*area)] : points[0]};
}

function sample(shape, key, near) {
    let seed = 2166136261;
    for (const char of key) seed = Math.imul(seed ^ char.charCodeAt(0), 16777619);
    function random() {
        seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
        return seed / 4294967296;
    }
    const {x,y,width,height} = shape;
    const radius = Math.max(.12, Math.min(3.5, Math.min(width,height)*.035));
    for (let i = 0; i < 900; i++) {
        const point = near ? near.map(v => v + (random()-.5)*2*radius) : [x+random()*width,y+random()*height];
        if (inside(point, shape.points)) return point;
    }
    return near ?? shape.center;
}

function territory(region, area) {
    const key = area + '|' + region;
    if (shapes.has(key)) return shapes.get(key);
    const name = aliases[region] ?? region.replace('обл.', 'область');
    const feature = area === 'foreign'
        ? geometry.countries.find(c => c.name === region || (region === 'Туркменистан' && c.code === 'TKM'))
        : geometry.regions.find(r => r.name === name);
    if (!feature) return null;
    const rings = feature.path.split('M').slice(1).map(segment => {
        const numbers = segment.match(/-?\d+(?:\.\d+)?/g).map(Number);
        return polygon(Array.from({length: numbers.length/2}, (_, i) => numbers.slice(2*i,2*i+2)));
    });
    const shape = rings.sort((a,b) => b.area-a.area)[0];
    const xs = shape.points.map(p => p[0]), ys = shape.points.map(p => p[1]);
    shape.x = Math.min(...xs);
    shape.y = Math.min(...ys);
    shape.width = Math.max(...xs) - shape.x;
    shape.height = Math.max(...ys) - shape.y;
    if (!inside(shape.center, shape.points)) shape.center = sample(shape, 'region|'+region);
    shapes.set(key, shape);
    return shape;
}

export function markerPoint(row, level) {
    const region = row.region || '—', city = row.city || '—';
    const shape = territory(region, row.area);
    if (!shape) return null;
    if (level === 'region') return shape.center;
    const cityPoint = sample(shape, ['city',region,city].join('|'));
    if (level === 'city') return cityPoint;
    return sample(shape, ['site',region,city,row.place].join('|'), cityPoint);
}

export function clusters(nodes, zoom) {
    const result = [];
    for (const node of nodes.filter(n => n.point)) {
        const [x,y] = node.point;
        const group = result.find(g => Math.hypot(g.x-x,g.y-y)*zoom < 52);
        if (!group) {
            result.push({x,y,count:node.count,nodes:[node]});
            continue;
        }
        const total = group.count + node.count;
        group.x = (group.x*group.count+x*node.count)/total;
        group.y = (group.y*group.count+y*node.count)/total;
        group.count = total;
        group.nodes.push(node);
    }
    return result;
}
