import test from 'node:test';
import assert from 'node:assert/strict';
import { bends, cableMeters, cableSource, canLink, coordinates, network, outputs, trace } from '../../resources/js/pages/Topology/network.js';

test('Unmeasured points are never placed at a default location', () => {
    for (const pair of [[null,105],['',105],[0,0],[91,105],[-5,181]]) {
        assert.equal(coordinates(...pair), null);
    }
    assert.deepEqual(coordinates('-5.6','105.4'), [-5.6,105.4]);
});

test('Distribution path detects conflicting records, ambiguous names and cycles', () => {
    const data = {
        olts: [{id:1, name:'Core'}],
        pons: [{id:2, olt_id:1, name:'PON 2'}],
        boxes: [{id:3, device_type:'odc', nama:'Cabinet', pon_port_id:2},
            {id:4, nama:'Box', parent_type:'odc', parent_id:3}],
        customers: [{id:5, name:'Test', odp:'Box'}],
    };
    function route() {
        const index = network(data);
        return trace(index, index.get('customer:5'));
    }
    assert.deepEqual(route().path.map(p => p.type), ['OLT','PON','ODC','ODP','Pelanggan']);
    assert.equal(route().issue, '');
    data.customers[0].pon_port_id = 7;
    assert.equal(route().issue, 'Data OLT/PON berbeda');
    data.boxes.push({id:6, nama:'Box'});
    assert.equal(route().path.length, 1);
    data.customers[0].odp_id = 4;
    Object.assign(data.boxes[0], {parent_type:'odp', parent_id:4});
    assert.equal(route().issue, 'Jalur berputar');
});

test('Only ODP names can match legacy customers and explicit ODC conflicts are flagged', () => {
    const index = network({
        olts: [], pons: [], boxes: [{id:1, nama:'Cabinet', device_type:'odc'}],
        customers: [{id:2, odp:'Cabinet'}, {id:3, odp_id:1}],
    });
    assert.equal(index.get('customer:2').parent, null);
    assert.equal(trace(index, index.get('customer:3')).issue, 'Pelanggan perlu dipindahkan ke ODP');
});

test('Map selects a direct PON, hides cycles and protects shared ODP outputs', () => {
    const xy = {latitude:-5, longitude:105};
    const index = network({
        olts:[{id:1,...xy}],
        pons:[{id:3,olt_id:1,name:'PON 3'}, {id:4,olt_id:1,name:'PON 4'}],
        boxes:[
            {id:1,...xy, device_type:'odc',pon_port_id:3,total_ports:4},
            {id:2,...xy, parent_type:'odc',parent_id:1,parent_port:'2',pon_port_id:3,total_ports:8},
            {id:3,...xy, parent_type:'odp',parent_id:2,parent_port:'3'},
        ],
        customers:[{id:1,...xy,odp_id:2,odp_port_number:1}],
    });
    const [olt, odc, odp, next, client] = ['olt:1','box:1','box:2','box:3','customer:1'].map(k => index.get(k));
    assert.equal(canLink(index,null,olt,true), true);
    assert.equal(canLink(index,null,client,true), false);
    assert.equal(canLink(index,olt,odc,true), true);
    assert.equal(canLink(index,odc,odp,true), true);
    assert.equal(canLink(index,odp,odc,true), false);
    assert.equal(canLink(index,odp,odp,true), false);
    assert.equal(canLink(index,odc,client,true), false);
    assert.equal(canLink(index,odp,client,false), false);
    assert.equal(canLink(index,odp,client,true), true);
    assert.deepEqual(outputs(index,olt,next).map(p => p.used), [true,false]);
    assert.equal(outputs(index,olt,odc)[0].current,true);
    assert.equal(outputs(index,odc,next)[1].used,true);
    assert.deepEqual(outputs(index,odp,null).filter(p => p.used).map(p => p.id), [1,3]);
});

test('Cable length sums every leg and uses current endpoint coordinates', () => {
    const index = network({
        olts:[{id:1,latitude:0,longitude:100}], pons:[{id:2,olt_id:1}],
        boxes:[{id:3,pon_port_id:2,latitude:0.001,longitude:100.001,
            cable_path:{from:'olt:1',points:[[0,100.001]]}}], customers:[],
    });
    const to = index.get('box:3');
    const from = cableSource(index,to);
    const via = bends(from,to);
    assert.deepEqual(via, [[0,100.001]]);
    assert.ok(Math.abs(cableMeters([from.xy,...via,to.xy]) - 222.39) < .01);
    assert.ok(Math.abs(cableMeters([from.xy,to.xy]) - 157.25) < .01);
    assert.ok(Math.abs(cableMeters([from.xy,...via,[0.002,100.001]]) - 333.585) < .01);
    assert.equal(cableMeters([from.xy,from.xy]), 0);
    assert.deepEqual(bends({key:'olt:99'},to), []);
});
