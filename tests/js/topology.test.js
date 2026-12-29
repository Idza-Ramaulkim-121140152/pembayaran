import test from 'node:test';
import assert from 'node:assert/strict';
import { coordinates, network, trace } from '../../resources/js/pages/Topology/network.js';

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
