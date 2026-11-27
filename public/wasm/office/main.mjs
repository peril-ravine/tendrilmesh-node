// Compiles a dart2wasm-generated main module from `source` which can then
// instantiatable via the `instantiate` method.
//
// `source` needs to be a `Response` object (or promise thereof) e.g. created
// via the `fetch()` JS API.
export async function compileStreaming(source) {
  const builtins = {builtins: ['js-string']};
  return new CompiledApp(
      await WebAssembly.compileStreaming(source, builtins), builtins);
}

// Compiles a dart2wasm-generated wasm modules from `bytes` which is then
// instantiatable via the `instantiate` method.
export async function compile(bytes) {
  const builtins = {builtins: ['js-string']};
  return new CompiledApp(await WebAssembly.compile(bytes, builtins), builtins);
}

// DEPRECATED: Please use `compile` or `compileStreaming` to get a compiled app,
// use `instantiate` method to get an instantiated app and then call
// `invokeMain` to invoke the main function.
export async function instantiate(modulePromise, importObjectPromise) {
  var moduleOrCompiledApp = await modulePromise;
  if (!(moduleOrCompiledApp instanceof CompiledApp)) {
    moduleOrCompiledApp = new CompiledApp(moduleOrCompiledApp);
  }
  const instantiatedApp = await moduleOrCompiledApp.instantiate(await importObjectPromise);
  return instantiatedApp.instantiatedModule;
}

// DEPRECATED: Please use `compile` or `compileStreaming` to get a compiled app,
// use `instantiate` method to get an instantiated app and then call
// `invokeMain` to invoke the main function.
export const invoke = (moduleInstance, ...args) => {
  moduleInstance.exports.$invokeMain(args);
}

class CompiledApp {
  constructor(module, builtins) {
    this.module = module;
    this.builtins = builtins;
  }

  // The second argument is an options object containing:
  // `loadDeferredModules` is a JS function that takes an array of module names
  //   matching wasm files produced by the dart2wasm compiler. It also takes a
  //   callback that should be invoked for each loaded module with 2 arugments:
  //   (1) the module name, (2) the loaded module in a format supported by
  //   `WebAssembly.compile` or `WebAssembly.compileStreaming`. The callback
  //   returns a Promise that resolves when the module is instantiated.
  //   loadDeferredModules should return a Promise that resolves when all the
  //   modules have been loaded and the callback promises have resolved.
  // `loadDeferredId` is a JS function that takes load ID produced by the
  //   compiler when the `load-ids` option is passed. Each load ID maps to one
  //   or more wasm files as specified in the emitted JSON file. It also takes a
  //   callback that should be invoked for each loaded module with 2 arugments:
  //   (1) the module name, (2) the loaded module in a format supported by
  //   `WebAssembly.compile` or `WebAssembly.compileStreaming`. The callback
  //   returns a Promise that resolves when the module is instantiated.
  //   loadDeferredModules should return a Promise that resolves when all the
  //   modules have been loaded and the callback promises have resolved.
  // `loadDynamicModule` is a JS function that takes two string names matching,
  //   in order, a wasm file produced by the dart2wasm compiler during dynamic
  //   module compilation and a corresponding js file produced by the same
  //   compilation. It also takes a callback that should be invoked with the
  //   loaded module in a format supported by `WebAssembly.compile` or
  //   `WebAssembly.compileStreaming` and the result of using the JS 'import'
  //   API on the js file path. It should return a Promise that resolves when
  //   all the modules have been loaded and the callback promises have resolved.
  async instantiate(additionalImports,
      {loadDeferredModules, loadDynamicModule, loadDeferredId} = {}) {
    let dartInstance;

    // Prints to the console
    function printToConsole(value) {
      if (typeof dartPrint == "function") {
        dartPrint(value);
        return;
      }
      if (typeof console == "object" && typeof console.log != "undefined") {
        console.log(value);
        return;
      }
      if (typeof print == "function") {
        print(value);
        return;
      }

      throw "Unable to print message: " + value;
    }

    // A special symbol attached to functions that wrap Dart functions.
    const jsWrappedDartFunctionSymbol = Symbol("JSWrappedDartFunction");

    function finalizeWrapper(dartFunction, wrapped) {
      wrapped.dartFunction = dartFunction;
      wrapped[jsWrappedDartFunctionSymbol] = true;
      return wrapped;
    }

    // Imports
    const dart2wasm = {
            _4: (s) => +s,
      _5: Date.now,
      _7: s => new Date(s * 1000).getTimezoneOffset() * 60,
      _8: s => {
        if (!/^\s*[+-]?(?:Infinity|NaN|(?:\.\d+|\d+(?:\.\d*)?)(?:[eE][+-]?\d+)?)\s*$/.test(s)) {
          return NaN;
        }
        return parseFloat(s);
      },
      _12: () => {
        // On browsers return `globalThis.location.href`
        if (globalThis.location != null) {
          return globalThis.location.href;
        }
        return null;
      },
      _29: s => JSON.stringify(s),
      _30: s => printToConsole(s),
      _31: o => {
        if (o === null || o === undefined) return 0;
        if (typeof(o) === 'string') return 1;
        return 2;
      },
      _32: (o, p, r) => o.replaceAll(p, () => r),
      _33: (o, p, r) => o.replace(p, () => r),
      _34: Function.prototype.call.bind(String.prototype.toLowerCase),
      _35: s => s.toUpperCase(),
      _36: s => s.trim(),
      _37: s => s.trimLeft(),
      _38: s => s.trimRight(),
      _39: (string, times) => string.repeat(times),
      _40: Function.prototype.call.bind(String.prototype.indexOf),
      _41: (s, p, i) => s.lastIndexOf(p, i),
      _42: (string, token) => string.split(token),
      _43: Object.is,
      _47: (o, t) => typeof o === t,
      _48: (o, c) => o instanceof c,
      _103: () => new Array(),
      _104: x0 => new Array(x0),
      _106: x0 => x0.length,
      _108: (x0,x1) => x0[x1],
      _109: (x0,x1,x2) => { x0[x1] = x2 },
      _113: (x0,x1,x2) => new DataView(x0,x1,x2),
      _115: x0 => new Int8Array(x0),
      _116: (x0,x1,x2) => new Uint8Array(x0,x1,x2),
      _117: x0 => new Uint8Array(x0),
      _119: x0 => new Uint8ClampedArray(x0),
      _121: x0 => new Int16Array(x0),
      _123: x0 => new Uint16Array(x0),
      _125: x0 => new Int32Array(x0),
      _127: x0 => new Uint32Array(x0),
      _129: x0 => new Float32Array(x0),
      _131: x0 => new Float64Array(x0),
      _156: x0 => x0.random(),
      _159: () => globalThis.Math,
      _172: (ms, c) =>
      setTimeout(() => dartInstance.exports.$invokeCallback(c),ms),
      _173: (handle) => clearTimeout(handle),
      _174: (ms, c) =>
      setInterval(() => dartInstance.exports.$invokeCallback(c), ms),
      _175: (handle) => clearInterval(handle),
      _176: (c) =>
      queueMicrotask(() => dartInstance.exports.$invokeCallback(c)),
      _177: () => Date.now(),
      _178: () => new Error().stack,
      _179: (exn) => {
        let stackString = exn.toString();
        let frames = stackString.split('\n');
        let drop = 4;
        if (frames[0].startsWith('Error')) {
            drop += 1;
        }
        return frames.slice(drop).join('\n');
      },
      _180: (s, m) => {
        try {
          return new RegExp(s, m);
        } catch (e) {
          return String(e);
        }
      },
      _181: (x0,x1) => x0.exec(x1),
      _182: (x0,x1) => x0.test(x1),
      _185: o => o === undefined,
      _187: o => typeof o === 'function' && o[jsWrappedDartFunctionSymbol] === true,
      _190: o => o instanceof RegExp,
      _191: (l, r) => l === r,
      _192: o => o,
      _193: o => {
        if (o === undefined || o === null) return 0;
        if (typeof o === 'number') return 1;
        return 2;
      },
      _194: o => o,
      _195: o => {
        if (o === undefined || o === null) return 0;
        if (typeof o === 'boolean') return 1;
        return 2;
      },
      _196: o => o,
      _197: b => !!b,
      _198: o => o.length,
      _200: (o, i) => o[i],
      _201: f => f.dartFunction,
      _202: () => ({}),
      _203: () => [],
      _205: () => globalThis,
      _208: (o, p) => o[p],
      _209: (o, p, v) => o[p] = v,
      _212: o => String(o),
      _213: (p, s, f) => p.then(s, (e) => f(e, e === undefined)),
      _214: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._214(f,arguments.length,x0) }),
      _215: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._215(f,arguments.length,x0,x1) }),
      _216: o => {
        if (o === undefined) return 1;
        var type = typeof o;
        if (type === 'boolean') return 2;
        if (type === 'number') return 3;
        if (type === 'string') return 4;
        if (o instanceof Array) return 5;
        if (ArrayBuffer.isView(o)) {
          if (o instanceof Int8Array) return 6;
          if (o instanceof Uint8Array) return 7;
          if (o instanceof Uint8ClampedArray) return 8;
          if (o instanceof Int16Array) return 9;
          if (o instanceof Uint16Array) return 10;
          if (o instanceof Int32Array) return 11;
          if (o instanceof Uint32Array) return 12;
          if (o instanceof Float32Array) return 13;
          if (o instanceof Float64Array) return 14;
          if (o instanceof DataView) return 15;
        }
        if (o instanceof ArrayBuffer) return 16;
        // Feature check for `SharedArrayBuffer` before doing a type-check.
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
            return 17;
        }
        if (o instanceof Promise) return 18;
        return 19;
      },
      _217: o => [o],
      _218: (o0, o1) => [o0, o1],
      _219: (o0, o1, o2) => [o0, o1, o2],
      _220: (o0, o1, o2, o3) => [o0, o1, o2, o3],
      _221: (exn) => {
        if (exn instanceof Error) {
          return exn.stack;
        } else {
          return null;
        }
      },
      _222: (jsArray, jsArrayOffset, wasmArray, wasmArrayOffset, length) => {
        const getValue = dartInstance.exports.$wasmI8ArrayGet;
        for (let i = 0; i < length; i++) {
          jsArray[jsArrayOffset + i] = getValue(wasmArray, wasmArrayOffset + i);
        }
      },
      _223: (jsArray, jsArrayOffset, wasmArray, wasmArrayOffset, length) => {
        const setValue = dartInstance.exports.$wasmI8ArraySet;
        for (let i = 0; i < length; i++) {
          setValue(wasmArray, wasmArrayOffset + i, jsArray[jsArrayOffset + i]);
        }
      },
      _232: x0 => new ArrayBuffer(x0),
      _235: x0 => x0.index,
      _237: x0 => x0.flags,
      _238: x0 => x0.multiline,
      _239: x0 => x0.ignoreCase,
      _240: x0 => x0.unicode,
      _241: x0 => x0.dotAll,
      _242: (x0,x1) => { x0.lastIndex = x1 },
      _244: (o, p) => o[p],
      _245: (o, p, v) => o[p] = v,
      _247: () => new XMLHttpRequest(),
      _250: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _251: (x0,x1) => x0.send(x1),
      _252: x0 => x0.send(),
      _253: (x0,x1) => x0.createElement(x1),
      _255: (x0,x1) => x0.querySelector(x1),
      _256: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._256(f,arguments.length,x0) }),
      _257: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._257(f,arguments.length,x0) }),
      _258: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _259: (x0,x1,x2,x3) => x0.removeEventListener(x1,x2,x3),
      _260: x0 => x0.preventDefault(),
      _262: x0 => x0.stopPropagation(),
      _265: (x0,x1) => new WebSocket(x0,x1),
      _266: (x0,x1) => x0.send(x1),
      _267: (x0,x1,x2) => x0.close(x1,x2),
      _269: x0 => x0.close(),
      _270: x0 => x0.close(),
      _271: x0 => x0.getTracks(),
      _272: x0 => x0.stop(),
      _273: x0 => x0.getAudioTracks(),
      _274: x0 => x0.getVideoTracks(),
      _275: (x0,x1) => ({video: x0,audio: x1}),
      _276: (x0,x1) => x0.getUserMedia(x1),
      _277: (x0,x1,x2) => ({urls: x0,username: x1,credential: x2}),
      _278: x0 => ({iceServers: x0}),
      _279: x0 => new RTCPeerConnection(x0),
      _280: (x0,x1,x2) => x0.addTrack(x1,x2),
      _281: x0 => x0.toJSON(),
      _282: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._282(f,arguments.length,x0) }),
      _283: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._283(f,arguments.length,x0) }),
      _284: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._284(f,arguments.length,x0) }),
      _285: x0 => x0.createOffer(),
      _286: (x0,x1) => ({type: x0,sdp: x1}),
      _287: (x0,x1) => x0.setLocalDescription(x1),
      _288: (x0,x1) => ({type: x0,sdp: x1}),
      _289: x0 => x0.setLocalDescription(),
      _290: (x0,x1) => x0.setRemoteDescription(x1),
      _291: x0 => x0.createAnswer(),
      _292: (x0,x1,x2) => ({candidate: x0,sdpMid: x1,sdpMLineIndex: x2}),
      _293: (x0,x1) => x0.addIceCandidate(x1),
      _294: (x0,x1) => x0.getItem(x1),
      _295: (x0,x1,x2) => x0.setItem(x1,x2),
      _297: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _298: (x0,x1) => x0.appendChild(x1),
      _299: (x0,x1) => x0.getContext(x1),
      _304: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _306: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _312: (x0,x1) => x0.removeAttribute(x1),
      _314: (x0,x1) => x0.contains(x1),
      _315: (x0,x1) => x0.append(x1),
      _329: x0 => x0.remove(),
      _330: (x0,x1) => x0.hasAttribute(x1),
      _338: x0 => x0.focus(),
      _343: (x0,x1) => x0.createTextNode(x1),
      _351: (x0,x1) => x0.querySelectorAll(x1),
      _352: (x0,x1) => x0.item(x1),
      _353: (x0,x1) => x0.contains(x1),
      _354: (x0,x1) => x0.item(x1),
      _355: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _358: (x0,x1) => x0.querySelector(x1),
      _366: (x0,x1) => x0.getAttribute(x1),
      _373: (x0,x1) => x0.closest(x1),
      _374: (x0,x1,x2) => x0.prompt(x1,x2),
      _375: (x0,x1) => x0.item(x1),
      _380: x0 => x0.click(),
      _382: (x0,x1) => x0.confirm(x1),
      _395: (x0,x1,x2) => x0.setData(x1,x2),
      _401: x0 => x0.getBoundingClientRect(),
      _414: x0 => new BroadcastChannel(x0),
      _415: (x0,x1) => x0.getElementById(x1),
      _443: (x0,x1) => x0.postMessage(x1),
      _445: (x0,x1) => x0.removeItem(x1),
      _446: () => new FileReader(),
      _447: (x0,x1) => x0.readAsText(x1),
      _448: (x0,x1) => x0.querySelectorAll(x1),
      _449: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._449(f,arguments.length,x0) }),
      _450: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._450(f,arguments.length,x0) }),
      _451: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._451(f,arguments.length,x0) }),
      _452: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._452(f,arguments.length,x0) }),
      _453: (x0,x1) => x0.writeText(x1),
      _454: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._454(f,arguments.length,x0) }),
      _455: x0 => x0.print(),
      _456: (x0,x1,x2) => x0.open(x1,x2),
      _457: (x0,x1) => x0.replaceWith(x1),
      _458: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._458(f,arguments.length,x0) }),
      _459: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._459(f,arguments.length,x0) }),
      _460: x0 => x0.disconnect(),
      _461: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._461(f,arguments.length,x0) }),
      _462: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._462(f,arguments.length,x0,x1) }),
      _463: x0 => new MutationObserver(x0),
      _464: (x0,x1) => ({childList: x0,subtree: x1}),
      _465: (x0,x1,x2) => x0.observe(x1,x2),
      _652: (x0,x1,x2) => x0.open(x1,x2),
      _696: (x0,x1) => x0.cloneNode(x1),
      _697: x0 => x0.decode(),
      _698: (x0,x1,x2,x3,x4,x5) => x0.drawImage(x1,x2,x3,x4,x5),
      _699: (x0,x1) => x0.toDataURL(x1),
      _700: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._700(f,arguments.length,x0) }),
      _701: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._701(f,arguments.length,x0) }),
      _702: x0 => ({passive: x0}),
      _703: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._703(f,arguments.length,x0) }),
      _704: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._704(f,arguments.length,x0) }),
      _705: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._705(f,arguments.length,x0) }),
      _706: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._706(f,arguments.length,x0) }),
      _707: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._707(f,arguments.length,x0) }),
      _708: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._708(f,arguments.length,x0) }),
      _709: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._709(f,arguments.length,x0) }),
      _710: () => new FormData(),
      _711: (x0,x1,x2) => x0.append(x1,x2),
      _712: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._712(f,arguments.length,x0) }),
      _713: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._713(f,arguments.length,x0) }),
      _714: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._714(f,arguments.length,x0) }),
      _720: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._720(f,arguments.length,x0) }),
      _724: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._724(f,arguments.length,x0) }),
      _725: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
      _726: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._726(f,arguments.length,x0) }),
      _727: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._727(f,arguments.length,x0) }),
      _728: o => o instanceof Array,
      _731: (a, l) => a.length = l,
      _734: (a, s) => a.join(s),
      _737: (a, b) => a == b ? 0 : (a > b ? 1 : -1),
      _738: a => a.length,
      _740: (a, i) => a[i],
      _741: (a, i, v) => a[i] = v,
      _743: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _746: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _747: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _748: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _749: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _750: o => o instanceof Uint8ClampedArray,
      _751: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _752: o => o instanceof Uint16Array,
      _753: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _754: o => o instanceof Int16Array,
      _755: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _756: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _757: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _758: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _759: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _762: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _763: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _764: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _765: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _766: (a, i) => a.push(i),
      _767: (t, s) => t.set(s),
      _769: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _771: o => o.buffer,
      _772: o => o.byteOffset,
      _773: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _774: (b, o) => new DataView(b, o),
      _775: (b, o, l) => new DataView(b, o, l),
      _776: Function.prototype.call.bind(DataView.prototype.getUint8),
      _777: Function.prototype.call.bind(DataView.prototype.setUint8),
      _778: Function.prototype.call.bind(DataView.prototype.getInt8),
      _779: Function.prototype.call.bind(DataView.prototype.setInt8),
      _780: Function.prototype.call.bind(DataView.prototype.getUint16),
      _781: Function.prototype.call.bind(DataView.prototype.setUint16),
      _782: Function.prototype.call.bind(DataView.prototype.getInt16),
      _783: Function.prototype.call.bind(DataView.prototype.setInt16),
      _784: Function.prototype.call.bind(DataView.prototype.getUint32),
      _785: Function.prototype.call.bind(DataView.prototype.setUint32),
      _786: Function.prototype.call.bind(DataView.prototype.getInt32),
      _787: Function.prototype.call.bind(DataView.prototype.setInt32),
      _792: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _793: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _794: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _795: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _796: Function.prototype.call.bind(Number.prototype.toString),
      _797: Function.prototype.call.bind(BigInt.prototype.toString),
      _798: Function.prototype.call.bind(Number.prototype.toString),
      _799: (d, digits) => d.toFixed(digits),
      _834: (x0,x1) => { x0.onerror = x1 },
      _836: (x0,x1) => { x0.onload = x1 },
      _838: (x0,x1) => { x0.ontimeout = x1 },
      _848: (x0,x1) => { x0.timeout = x1 },
      _853: x0 => x0.status,
      _858: x0 => x0.responseText,
      _887: x0 => x0.length,
      _901: (x0,x1) => { x0.title = x1 },
      _932: x0 => x0.style,
      _1126: x0 => x0.isContentEditable,
      _1129: x0 => x0.dataset,
      _1135: (x0,x1) => { x0.tabIndex = x1 },
      _1136: (x0,x1) => x0[x1],
      _1137: (x0,x1,x2) => { x0[x1] = x2 },
      _1185: x0 => x0.content,
      _1289: (x0,x1) => { x0.target = x1 },
      _1291: (x0,x1) => { x0.download = x1 },
      _1295: (x0,x1) => { x0.rel = x1 },
      _1302: (x0,x1) => { x0.text = x1 },
      _1316: (x0,x1) => { x0.href = x1 },
      _1363: (x0,x1) => { x0.src = x1 },
      _1508: (x0,x1) => { x0.playsInline = x1 },
      _1536: (x0,x1) => { x0.src = x1 },
      _1538: (x0,x1) => { x0.srcObject = x1 },
      _1562: (x0,x1) => { x0.autoplay = x1 },
      _1566: (x0,x1) => { x0.controls = x1 },
      _1570: (x0,x1) => { x0.muted = x1 },
      _1844: (x0,x1) => { x0.htmlFor = x1 },
      _1856: (x0,x1) => { x0.accept = x1 },
      _1863: x0 => x0.checked,
      _1864: (x0,x1) => { x0.checked = x1 },
      _1868: (x0,x1) => { x0.disabled = x1 },
      _1870: x0 => x0.files,
      _1888: (x0,x1) => { x0.max = x1 },
      _1892: (x0,x1) => { x0.min = x1 },
      _1896: (x0,x1) => { x0.multiple = x1 },
      _1898: (x0,x1) => { x0.name = x1 },
      _1902: (x0,x1) => { x0.placeholder = x1 },
      _1906: (x0,x1) => { x0.required = x1 },
      _1912: (x0,x1) => { x0.step = x1 },
      _1914: (x0,x1) => { x0.type = x1 },
      _1917: x0 => x0.value,
      _1918: (x0,x1) => { x0.value = x1 },
      _1952: (x0,x1) => { x0.disabled = x1 },
      _1967: (x0,x1) => { x0.type = x1 },
      _1990: (x0,x1) => { x0.disabled = x1 },
      _2001: x0 => x0.options,
      _2006: (x0,x1) => { x0.selectedIndex = x1 },
      _2007: x0 => x0.value,
      _2008: (x0,x1) => { x0.value = x1 },
      _2022: (x0,x1) => { x0.label = x1 },
      _2026: (x0,x1) => { x0.selected = x1 },
      _2028: (x0,x1) => { x0.value = x1 },
      _2030: (x0,x1) => { x0.text = x1 },
      _2054: (x0,x1) => { x0.placeholder = x1 },
      _2060: (x0,x1) => { x0.rows = x1 },
      _2066: x0 => x0.value,
      _2067: (x0,x1) => { x0.value = x1 },
      _2209: x0 => x0.width,
      _2210: (x0,x1) => { x0.width = x1 },
      _2211: x0 => x0.height,
      _2212: (x0,x1) => { x0.height = x1 },
      _2589: (x0,x1) => { x0.dropEffect = x1 },
      _2591: (x0,x1) => { x0.effectAllowed = x1 },
      _2606: x0 => x0.dataTransfer,
      _2610: () => globalThis.window,
      _2647: x0 => x0.location,
      _2666: x0 => x0.navigator,
      _2930: x0 => x0.localStorage,
      _2938: (x0,x1) => { x0.href = x1 },
      _2939: x0 => x0.origin,
      _2948: x0 => x0.pathname,
      _3032: x0 => x0.clipboard,
      _3037: x0 => x0.mediaDevices,
      _3104: x0 => x0.data,
      _3476: x0 => x0.readyState,
      _3485: x0 => x0.protocol,
      _3489: (x0,x1) => { x0.binaryType = x1 },
      _3492: x0 => x0.code,
      _3493: x0 => x0.reason,
      _3553: x0 => x0.signalingState,
      _3556: x0 => x0.connectionState,
      _3561: (x0,x1) => { x0.onicecandidate = x1 },
      _3571: (x0,x1) => { x0.onconnectionstatechange = x1 },
      _3575: (x0,x1) => { x0.ontrack = x1 },
      _3583: x0 => x0.type,
      _3585: x0 => x0.sdp,
      _3616: x0 => x0.candidate,
      _3794: x0 => x0.streams,
      _5153: x0 => x0.target,
      _5201: x0 => x0.length,
      _5203: x0 => x0.length,
      _5238: x0 => x0.nodeType,
      _5241: x0 => x0.isConnected,
      _5243: x0 => x0.parentNode,
      _5245: x0 => x0.childNodes,
      _5246: x0 => x0.firstChild,
      _5250: x0 => x0.nodeValue,
      _5252: x0 => x0.textContent,
      _5253: (x0,x1) => { x0.textContent = x1 },
      _5257: () => globalThis.document,
      _5314: x0 => x0.documentElement,
      _5335: x0 => x0.body,
      _5337: x0 => x0.head,
      _5378: x0 => x0.activeElement,
      _5658: x0 => x0.tagName,
      _5660: (x0,x1) => { x0.id = x1 },
      _5662: (x0,x1) => { x0.className = x1 },
      _5663: x0 => x0.classList,
      _5670: (x0,x1) => { x0.scrollTop = x1 },
      _5673: x0 => x0.scrollWidth,
      _5674: x0 => x0.scrollHeight,
      _5677: x0 => x0.clientWidth,
      _5678: x0 => x0.clientHeight,
      _5683: x0 => x0.innerHTML,
      _5684: (x0,x1) => { x0.innerHTML = x1 },
      _5685: x0 => x0.outerHTML,
      _5687: x0 => x0.children,
      _5989: x0 => x0.clientX,
      _5990: x0 => x0.clientY,
      _5991: x0 => x0.ctrlKey,
      _5992: x0 => x0.shiftKey,
      _5994: x0 => x0.metaKey,
      _5995: x0 => x0.button,
      _6056: x0 => x0.deltaY,
      _6088: x0 => x0.key,
      _6091: x0 => x0.ctrlKey,
      _6092: x0 => x0.shiftKey,
      _6094: x0 => x0.metaKey,
      _7186: x0 => x0.type,
      _7199: x0 => x0.length,
      _7206: x0 => x0.result,
      _8510: (x0,x1) => { x0.enabled = x1 },
      _9718: (x0,x1) => { x0.cssText = x1 },
      _9774: (x0,x1) => { x0.background = x1 },
      _9782: (x0,x1) => { x0.backgroundColor = x1 },
      _10024: (x0,x1) => { x0.color = x1 },
      _10096: (x0,x1) => { x0.cursor = x1 },
      _10106: (x0,x1) => { x0.display = x1 },
      _10138: (x0,x1) => { x0.flex = x1 },
      _10148: (x0,x1) => { x0.flexShrink = x1 },
      _10182: (x0,x1) => { x0.fontSize = x1 },
      _10270: (x0,x1) => { x0.height = x1 },
      _10326: (x0,x1) => { x0.left = x1 },
      _10356: (x0,x1) => { x0.margin = x1 },
      _10436: (x0,x1) => { x0.maxHeight = x1 },
      _10442: (x0,x1) => { x0.maxWidth = x1 },
      _10452: (x0,x1) => { x0.minWidth = x1 },
      _10482: (x0,x1) => { x0.opacity = x1 },
      _10488: (x0,x1) => { x0.outline = x1 },
      _10492: (x0,x1) => { x0.outlineOffset = x1 },
      _10532: (x0,x1) => { x0.overflowY = x1 },
      _10596: (x0,x1) => { x0.position = x1 },
      _10888: (x0,x1) => { x0.top = x1 },
      _10916: (x0,x1) => { x0.userSelect = x1 },
      _10934: (x0,x1) => { x0.visibility = x1 },
      _10960: (x0,x1) => { x0.width = x1 },
      _11673: x0 => x0.width,
      _11675: x0 => x0.height,

    };

    const baseImports = {
      dart2wasm: dart2wasm,
      Math: Math,
      Date: Date,
      Object: Object,
      Array: Array,
      Reflect: Reflect,
      WebAssembly: {
        JSTag: WebAssembly.JSTag,
      },
      "": new Proxy({}, { get(_, prop) { return prop; } }),

    };

    const jsStringPolyfill = {
      "charCodeAt": (s, i) => s.charCodeAt(i),
      "compare": (s1, s2) => {
        if (s1 < s2) return -1;
        if (s1 > s2) return 1;
        return 0;
      },
      "concat": (s1, s2) => s1 + s2,
      "equals": (s1, s2) => s1 === s2,
      "fromCharCode": (i) => String.fromCharCode(i),
      "length": (s) => s.length,
      "substring": (s, a, b) => s.substring(a, b),
      "fromCharCodeArray": (a, start, end) => {
        if (end <= start) return '';

        const read = dartInstance.exports.$wasmI16ArrayGet;
        let result = '';
        let index = start;
        const chunkLength = Math.min(end - index, 500);
        let array = new Array(chunkLength);
        while (index < end) {
          const newChunkLength = Math.min(end - index, 500);
          for (let i = 0; i < newChunkLength; i++) {
            array[i] = read(a, index++);
          }
          if (newChunkLength < chunkLength) {
            array = array.slice(0, newChunkLength);
          }
          result += String.fromCharCode(...array);
        }
        return result;
      },
      "intoCharCodeArray": (s, a, start) => {
        if (s === '') return 0;

        const write = dartInstance.exports.$wasmI16ArraySet;
        for (var i = 0; i < s.length; ++i) {
          write(a, start++, s.charCodeAt(i));
        }
        return s.length;
      },
      "test": (s) => typeof s == "string",
    };


    

    dartInstance = await WebAssembly.instantiate(this.module, {
      ...baseImports,
      ...additionalImports,
      
      "wasm:js-string": jsStringPolyfill,
    });
    dartInstance.exports.$setThisModule(dartInstance);

    return new InstantiatedApp(this, dartInstance);
  }
}

class InstantiatedApp {
  constructor(compiledApp, instantiatedModule) {
    this.compiledApp = compiledApp;
    this.instantiatedModule = instantiatedModule;
  }

  // Call the main function with the given arguments.
  invokeMain(...args) {
    this.instantiatedModule.exports.$invokeMain(args);
  }
}
