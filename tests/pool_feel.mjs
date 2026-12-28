import assert from 'node:assert/strict';
import {advance} from '../games/eight-ball/motion.js';
import {holes, rails, shotSpeed, step, strike, moving} from '../games/eight-ball/table.js';

function roll(power,y=0){
  const b={x:0,y:0};
  strike(b,0,shotSpeed(power),{x:0,y});
  advance(b,90);
  assert.equal(b.vx,0);
  return b.x;
}

// Free rolls in table lengths. Ranges allow for the capture and pullback resolution.
for(const [power,min,max] of [[9.615,.105,.117],[15.385,.28,.32],[20.192,.49,.53]]){
  const distance=roll(power)/1027;
  assert(distance>=min && distance<=max, 'soft roll at '+power);
}
assert.equal(shotSpeed(5),62);
assert.equal(shotSpeed(24),341);
assert.equal(shotSpeed(100),2600);
// A long, soft draw should reach the rail half a table away. Firm
// draw retains the previous tip offset and still reverses on contact.
assert(roll(33.5,.886) > 1027/2);
const cue={n:0,x:250,y:337.5}, target={n:1,x:330,y:337.5,vx:0,vy:0};
strike(cue,0,shotSpeed(48),{x:0,y:.9});
assert(Math.abs(cue.wy*15.5/cue.vx+1.575)<1e-10);
for(let i=0;i<45;i++)step([cue,target],1/120);
assert(cue.vx<0 && target.vx>0);
for(const spin of [-1,-.5,0,.25,.5,.75,.9,1]){
  let previous=0;
  for(let i=500;i<=10000;i++){
    const distance=roll(i/100,spin);
    assert(distance>previous, 'free travel must increase with power at spin '+spin);
    previous=distance;
  }
}

// Check the actual opening, including deflections off the jaws on both sides.
const center=(rails[0][2]+rails[1][0])/2;
assert.equal(holes[1][0],center);
assert.equal(holes[4][0],center);
function approach(offset,side,angle,power){
  const b={n:0,x:center+offset,y:337.5+side*166.5};
  strike(b,side*(Math.PI/2+angle),shotSpeed(power),{x:0,y:0});
  const contacts=[];
  for(let i=0;i<180 && moving([b]) && contacts.length<3;i++){
    step([b],1/120,event=>contacts.push(event.type));
    if(side*b.vy<0 && side*(b.y-337.5)<165) break;
  }
  return contacts;
}
for(const power of [12,25,50,90]){
  assert.deepEqual(approach(0,-1,0,power),['pocket']);
  assert.equal(approach(40,-1,0,power)[0],'rail');
  for(const angle of [0,.08,-.08])for(let x=0;x<=35;x++){
    const upper=approach(x,-1,angle,power);
    assert.deepEqual(upper,approach(-x,-1,-angle,power));
    assert.deepEqual(upper,approach(x,1,angle,power));
  }
}
console.log('PASS Pool power, free travel and mirrored side pockets');
