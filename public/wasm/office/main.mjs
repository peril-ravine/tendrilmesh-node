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
            _1: (decoder, codeUnits) => decoder.decode(codeUnits),
      _2: () => new TextDecoder("utf-8", {fatal: true}),
      _3: () => new TextDecoder("utf-8", {fatal: false}),
      _4: (s) => +s,
      _5: Date.now,
      _7: s => new Date(s * 1000).getTimezoneOffset() * 60,
      _8: s => {
        if (!/^\s*[+-]?(?:Infinity|NaN|(?:\.\d+|\d+(?:\.\d*)?)(?:[eE][+-]?\d+)?)\s*$/.test(s)) {
          return NaN;
        }
        return parseFloat(s);
      },
      _9: () => typeof dartUseDateNowForTicks !== "undefined",
      _10: () => 1000 * performance.now(),
      _11: () => Date.now(),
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
      _49: o => Object.keys(o),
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
      _157: (x0,x1) => x0.getRandomValues(x1),
      _158: () => globalThis.crypto,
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
      _189: o => {
        const proto = Object.getPrototypeOf(o);
        return proto === Object.prototype || proto === null;
      },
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
      _226: (jsArray, jsArrayOffset, wasmArray, wasmArrayOffset, length) => {
        const getValue = dartInstance.exports.$wasmI32ArrayGet;
        for (let i = 0; i < length; i++) {
          jsArray[jsArrayOffset + i] = getValue(wasmArray, wasmArrayOffset + i);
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
      _243: (o, p) => p in o,
      _244: (o, p) => o[p],
      _245: (o, p, v) => o[p] = v,
      _247: (x0,x1,x2,x3) => ({name: x0,iv: x1,additionalData: x2,tagLength: x3}),
      _248: x0 => globalThis.window.crypto.getRandomValues(x0),
      _249: (x0,x1,x2,x3) => ({crv: x0,d: x1,kty: x2,x: x3}),
      _250: (x0,x1,x2) => ({crv: x0,kty: x1,x: x2}),
      _251: (x0,x1) => ({name: x0,public: x1}),
      _252: x0 => ({name: x0}),
      _253: (x0,x1) => ({name: x0,length: x1}),
      _267: (x0,x1) => ({name: x0,hash: x1}),
      _268: (x0,x1,x2,x3) => ({name: x0,hash: x1,salt: x2,info: x3}),
      _269: x0 => x0.close(),
      _270: x0 => x0.getTracks(),
      _271: x0 => x0.stop(),
      _272: x0 => x0.getAudioTracks(),
      _273: x0 => x0.getVideoTracks(),
      _274: (x0,x1) => ({video: x0,audio: x1}),
      _275: (x0,x1) => x0.getUserMedia(x1),
      _276: (x0,x1,x2) => ({urls: x0,username: x1,credential: x2}),
      _277: x0 => ({iceServers: x0}),
      _278: x0 => new RTCPeerConnection(x0),
      _279: (x0,x1,x2) => x0.addTrack(x1,x2),
      _280: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._280(f,arguments.length,x0) }),
      _281: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._281(f,arguments.length,x0) }),
      _282: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._282(f,arguments.length,x0) }),
      _283: x0 => x0.createOffer(),
      _284: (x0,x1) => ({type: x0,sdp: x1}),
      _285: (x0,x1) => x0.setLocalDescription(x1),
      _286: (x0,x1) => ({type: x0,sdp: x1}),
      _287: x0 => x0.setLocalDescription(),
      _288: (x0,x1) => x0.setRemoteDescription(x1),
      _289: x0 => x0.createAnswer(),
      _290: (x0,x1,x2) => ({candidate: x0,sdpMid: x1,sdpMLineIndex: x2}),
      _291: (x0,x1) => x0.addIceCandidate(x1),
      _292: (x0,x1) => x0.createElement(x1),
      _293: (x0,x1) => x0.append(x1),
      _294: (x0,x1) => x0.querySelectorAll(x1),
      _295: (x0,x1) => x0.item(x1),
      _296: (x0,x1) => x0.getAttribute(x1),
      _297: (x0,x1,x2) => x0.toggle(x1,x2),
      _298: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _299: (x0,x1) => x0.closest(x1),
      _300: (x0,x1) => x0.querySelector(x1),
      _301: (x0,x1) => x0.item(x1),
      _302: x0 => x0.focus(),
      _303: (x0,x1) => x0.hasAttribute(x1),
      _304: (x0,x1,x2) => x0.prompt(x1,x2),
      _305: (x0,x1) => x0.item(x1),
      _306: (x0,x1) => ({method: x0,headers: x1}),
      _307: (x0,x1,x2) => x0.fetch(x1,x2),
      _308: x0 => x0.blob(),
      _309: x0 => globalThis.URL.createObjectURL(x0),
      _310: (x0,x1) => x0.appendChild(x1),
      _311: x0 => x0.click(),
      _312: x0 => x0.remove(),
      _313: x0 => globalThis.URL.revokeObjectURL(x0),
      _314: x0 => x0.preventDefault(),
      _315: (x0,x1) => x0.confirm(x1),
      _316: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._316(f,arguments.length,x0) }),
      _317: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _318: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._318(f,arguments.length,x0) }),
      _319: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._319(f,arguments.length,x0) }),
      _320: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._320(f,arguments.length,x0) }),
      _321: x0 => ({bubbles: x0}),
      _322: (x0,x1) => new Event(x0,x1),
      _323: (x0,x1) => x0.dispatchEvent(x1),
      _324: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._324(f,arguments.length,x0) }),
      _325: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._325(f,arguments.length,x0) }),
      _326: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._326(f,arguments.length,x0) }),
      _327: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._327(f,arguments.length,x0) }),
      _328: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._328(f,arguments.length,x0) }),
      _329: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _330: (x0,x1,x2) => x0.setData(x1,x2),
      _331: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._331(f,arguments.length,x0) }),
      _332: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._332(f,arguments.length,x0) }),
      _333: (x0,x1) => x0.getData(x1),
      _334: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._334(f,arguments.length,x0) }),
      _335: (x0,x1) => x0.add(x1),
      _336: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._336(f,arguments.length,x0) }),
      _337: x0 => x0.getBoundingClientRect(),
      _338: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._338(f,arguments.length,x0) }),
      _339: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _340: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._340(f,arguments.length,x0) }),
      _341: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._341(f,arguments.length,x0) }),
      _342: (x0,x1) => x0.remove(x1),
      _343: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._343(f,arguments.length,x0) }),
      _344: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._344(f,arguments.length,x0) }),
      _345: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._345(f,arguments.length,x0) }),
      _346: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._346(f,arguments.length,x0) }),
      _347: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._347(f,arguments.length,x0) }),
      _348: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._348(f,arguments.length,x0) }),
      _349: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._349(f,arguments.length,x0) }),
      _353: (x0,x1) => x0.item(x1),
      _354: (x0,x1) => x0.removeAttribute(x1),
      _355: (x0,x1) => x0.removeChild(x1),
      _356: x0 => new BroadcastChannel(x0),
      _357: (x0,x1) => x0.getElementById(x1),
      _363: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._363(f,arguments.length,x0) }),
      _364: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._364(f,arguments.length,x0) }),
      _365: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._365(f,arguments.length,x0) }),
      _366: (x0,x1) => x0.replaceWith(x1),
      _367: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._367(f,arguments.length,x0) }),
      _368: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._368(f,arguments.length,x0) }),
      _369: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._369(f,arguments.length,x0) }),
      _370: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._370(f,arguments.length,x0) }),
      _371: x0 => x0.hasChildNodes(),
      _372: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._372(f,arguments.length,x0) }),
      _373: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._373(f,arguments.length,x0) }),
      _374: (x0,x1) => x0.prompt(x1),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._378(f,arguments.length,x0) }),
      _379: (x0,x1) => x0.getItem(x1),
      _380: (x0,x1,x2) => x0.setItem(x1,x2),
      _381: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._381(f,arguments.length,x0) }),
      _382: (x0,x1) => x0.contains(x1),
      _383: (x0,x1) => x0.postMessage(x1),
      _385: (x0,x1) => x0.querySelector(x1),
      _386: x0 => x0.stopPropagation(),
      _387: (x0,x1) => x0.removeItem(x1),
      _388: (x0,x1) => x0.assign(x1),
      _389: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._389(f,arguments.length,x0) }),
      _390: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._390(f,arguments.length,x0) }),
      _391: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._391(f,arguments.length,x0) }),
      _392: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._392(f,arguments.length,x0) }),
      _393: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._393(f,arguments.length,x0) }),
      _394: () => new FileReader(),
      _395: (x0,x1) => x0.readAsText(x1),
      _396: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._396(f,arguments.length,x0) }),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._398(f,arguments.length,x0) }),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._401(f,arguments.length,x0) }),
      _402: (x0,x1) => x0.createTextNode(x1),
      _403: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._403(f,arguments.length,x0) }),
      _404: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._404(f,arguments.length,x0) }),
      _405: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._405(f,arguments.length,x0) }),
      _406: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._406(f,arguments.length,x0) }),
      _407: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._407(f,arguments.length,x0) }),
      _408: (x0,x1) => x0.querySelectorAll(x1),
      _409: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._409(f,arguments.length,x0) }),
      _410: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._410(f,arguments.length,x0) }),
      _411: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._411(f,arguments.length,x0) }),
      _412: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._412(f,arguments.length,x0) }),
      _413: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._413(f,arguments.length,x0) }),
      _414: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._414(f,arguments.length,x0) }),
      _415: (x0,x1) => x0.writeText(x1),
      _416: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._416(f,arguments.length,x0) }),
      _417: x0 => x0.print(),
      _418: () => new XMLHttpRequest(),
      _419: (x0,x1,x2) => x0.open(x1,x2),
      _420: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _421: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._421(f,arguments.length,x0) }),
      _422: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._422(f,arguments.length,x0) }),
      _423: x0 => x0.send(),
      _424: x0 => new Blob(x0),
      _425: x0 => x0.arrayBuffer(),
      _426: x0 => ({type: x0}),
      _427: (x0,x1,x2) => new File(x0,x1,x2),
      _428: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._428(f,arguments.length,x0) }),
      _429: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._429(f,arguments.length,x0) }),
      _430: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._430(f,arguments.length,x0) }),
      _431: (x0,x1,x2) => x0.open(x1,x2),
      _432: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._432(f,arguments.length,x0) }),
      _433: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._433(f,arguments.length,x0) }),
      _434: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._434(f,arguments.length,x0) }),
      _435: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._435(f,arguments.length,x0) }),
      _436: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._436(f,arguments.length,x0) }),
      _437: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._437(f,arguments.length,x0) }),
      _438: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._438(f,arguments.length,x0) }),
      _439: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._439(f,arguments.length,x0) }),
      _440: x0 => x0.disconnect(),
      _441: (x0,x1) => x0.contains(x1),
      _442: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._442(f,arguments.length,x0) }),
      _443: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._443(f,arguments.length,x0,x1) }),
      _444: x0 => new MutationObserver(x0),
      _445: (x0,x1) => ({childList: x0,subtree: x1}),
      _446: (x0,x1,x2) => x0.observe(x1,x2),
      _449: (x0,x1) => x0.send(x1),
      _451: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._451(f,arguments.length,x0) }),
      _452: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._452(f,arguments.length,x0) }),
      _453: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _454: (x0,x1,x2,x3) => x0.removeEventListener(x1,x2,x3),
      _458: (x0,x1) => new WebSocket(x0,x1),
      _459: (x0,x1) => x0.send(x1),
      _460: (x0,x1,x2) => x0.close(x1,x2),
      _462: x0 => x0.close(),
      _464: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._464(f,arguments.length,x0,x1) }),
      _465: () => ({}),
      _495: (x0,x1) => x0.getContext(x1),
      _526: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._526(f,arguments.length,x0) }),
      _527: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._527(f,arguments.length,x0) }),
      _528: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._528(f,arguments.length,x0) }),
      _529: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._529(f,arguments.length,x0) }),
      _530: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._530(f,arguments.length,x0) }),
      _531: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._531(f,arguments.length,x0) }),
      _532: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._532(f,arguments.length,x0) }),
      _533: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._533(f,arguments.length,x0) }),
      _556: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._556(f,arguments.length,x0) }),
      _557: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._557(f,arguments.length,x0) }),
      _558: (x0,x1) => x0.alert(x1),
      _559: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._559(f,arguments.length,x0) }),
      _560: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._560(f,arguments.length,x0) }),
      _561: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._561(f,arguments.length,x0) }),
      _562: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._562(f,arguments.length,x0) }),
      _563: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._563(f,arguments.length,x0) }),
      _564: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._564(f,arguments.length,x0) }),
      _565: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._565(f,arguments.length,x0) }),
      _566: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._566(f,arguments.length,x0) }),
      _567: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._567(f,arguments.length,x0) }),
      _568: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._568(f,arguments.length,x0) }),
      _569: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._569(f,arguments.length,x0) }),
      _570: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._570(f,arguments.length,x0) }),
      _571: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._571(f,arguments.length,x0) }),
      _572: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._572(f,arguments.length,x0) }),
      _573: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._573(f,arguments.length,x0) }),
      _574: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._574(f,arguments.length,x0) }),
      _578: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._578(f,arguments.length,x0) }),
      _579: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._579(f,arguments.length,x0) }),
      _580: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._580(f,arguments.length,x0) }),
      _581: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._581(f,arguments.length,x0) }),
      _582: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._582(f,arguments.length,x0) }),
      _583: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._583(f,arguments.length,x0) }),
      _584: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._584(f,arguments.length,x0) }),
      _585: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._585(f,arguments.length,x0) }),
      _586: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._586(f,arguments.length,x0) }),
      _587: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._587(f,arguments.length,x0) }),
      _588: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._588(f,arguments.length,x0) }),
      _589: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._589(f,arguments.length,x0) }),
      _590: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._590(f,arguments.length,x0) }),
      _591: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._591(f,arguments.length,x0) }),
      _592: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._592(f,arguments.length,x0) }),
      _593: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._593(f,arguments.length,x0) }),
      _594: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._594(f,arguments.length,x0) }),
      _595: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._595(f,arguments.length,x0) }),
      _596: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._596(f,arguments.length,x0) }),
      _597: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._597(f,arguments.length,x0) }),
      _598: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._598(f,arguments.length,x0) }),
      _599: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._599(f,arguments.length,x0) }),
      _600: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._600(f,arguments.length,x0) }),
      _601: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._601(f,arguments.length,x0) }),
      _602: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._602(f,arguments.length,x0) }),
      _603: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._603(f,arguments.length,x0) }),
      _604: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._604(f,arguments.length,x0) }),
      _605: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._605(f,arguments.length,x0) }),
      _618: (x0,x1,x2) => x0.createElementNS(x1,x2),
      _655: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._655(f,arguments.length,x0) }),
      _656: (x0,x1) => x0.cloneNode(x1),
      _657: x0 => x0.decode(),
      _658: (x0,x1,x2,x3,x4,x5) => x0.drawImage(x1,x2,x3,x4,x5),
      _659: (x0,x1) => x0.toDataURL(x1),
      _660: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._660(f,arguments.length,x0) }),
      _661: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._661(f,arguments.length,x0) }),
      _662: x0 => ({passive: x0}),
      _663: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._663(f,arguments.length,x0) }),
      _664: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._664(f,arguments.length,x0) }),
      _665: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._665(f,arguments.length,x0) }),
      _666: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._666(f,arguments.length,x0) }),
      _667: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._667(f,arguments.length,x0) }),
      _668: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._668(f,arguments.length,x0) }),
      _669: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._669(f,arguments.length,x0) }),
      _670: () => new FormData(),
      _671: (x0,x1,x2) => x0.append(x1,x2),
      _672: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._672(f,arguments.length,x0) }),
      _673: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._673(f,arguments.length,x0) }),
      _674: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._674(f,arguments.length,x0) }),
      _678: x0 => new Event(x0),
      _679: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._679(f,arguments.length,x0) }),
      _680: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._680(f,arguments.length,x0) }),
      _681: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._681(f,arguments.length,x0) }),
      _683: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _684: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._684(f,arguments.length,x0) }),
      _685: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._685(f,arguments.length,x0) }),
      _686: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._686(f,arguments.length,x0) }),
      _687: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._687(f,arguments.length,x0) }),
      _688: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
      _689: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._689(f,arguments.length,x0) }),
      _690: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._690(f,arguments.length,x0) }),
      _695: (x0,x1) => x0.querySelectorAll(x1),
      _700: o => o instanceof Array,
      _703: (a, l) => a.length = l,
      _706: (a, s) => a.join(s),
      _707: (a, s, e) => a.slice(s, e),
      _709: (a, b) => a == b ? 0 : (a > b ? 1 : -1),
      _710: a => a.length,
      _711: (a, l) => a.length = l,
      _712: (a, i) => a[i],
      _713: (a, i, v) => a[i] = v,
      _715: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _716: (o, offsetInBytes, lengthInBytes) => {
        var dst = new ArrayBuffer(lengthInBytes);
        new Uint8Array(dst).set(new Uint8Array(o, offsetInBytes, lengthInBytes));
        return new DataView(dst);
      },
      _718: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _719: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _720: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _721: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _722: o => o instanceof Uint8ClampedArray,
      _723: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _724: o => o instanceof Uint16Array,
      _725: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _726: o => o instanceof Int16Array,
      _727: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _728: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _729: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _730: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _731: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _734: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _735: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _736: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _737: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _738: (a, i) => a.push(i),
      _739: (t, s) => t.set(s),
      _740: l => new DataView(new ArrayBuffer(l)),
      _741: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _743: o => o.buffer,
      _744: o => o.byteOffset,
      _745: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _746: (b, o) => new DataView(b, o),
      _747: (b, o, l) => new DataView(b, o, l),
      _748: Function.prototype.call.bind(DataView.prototype.getUint8),
      _749: Function.prototype.call.bind(DataView.prototype.setUint8),
      _750: Function.prototype.call.bind(DataView.prototype.getInt8),
      _751: Function.prototype.call.bind(DataView.prototype.setInt8),
      _752: Function.prototype.call.bind(DataView.prototype.getUint16),
      _753: Function.prototype.call.bind(DataView.prototype.setUint16),
      _754: Function.prototype.call.bind(DataView.prototype.getInt16),
      _755: Function.prototype.call.bind(DataView.prototype.setInt16),
      _756: Function.prototype.call.bind(DataView.prototype.getUint32),
      _757: Function.prototype.call.bind(DataView.prototype.setUint32),
      _758: Function.prototype.call.bind(DataView.prototype.getInt32),
      _759: Function.prototype.call.bind(DataView.prototype.setInt32),
      _764: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _765: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _766: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _767: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _768: Function.prototype.call.bind(Number.prototype.toString),
      _769: Function.prototype.call.bind(BigInt.prototype.toString),
      _770: Function.prototype.call.bind(Number.prototype.toString),
      _771: (d, digits) => d.toFixed(digits),
      _774: (d, precision) => d.toPrecision(precision),
      _780: () => globalThis.window.isSecureContext,
      _781: () => globalThis.crypto.subtle,
      _782: (x0,x1,x2) => globalThis.crypto.subtle.decrypt(x0,x1,x2),
      _783: (x0,x1,x2) => globalThis.crypto.subtle.deriveBits(x0,x1,x2),
      _785: (x0,x1) => globalThis.crypto.subtle.digest(x0,x1),
      _786: (x0,x1,x2) => globalThis.crypto.subtle.encrypt(x0,x1,x2),
      _787: (x0,x1) => globalThis.crypto.subtle.exportKey(x0,x1),
      _788: (x0,x1,x2) => globalThis.crypto.subtle.generateKey(x0,x1,x2),
      _789: (x0,x1,x2,x3,x4) => globalThis.crypto.subtle.importKey(x0,x1,x2,x3,x4),
      _790: (x0,x1,x2) => globalThis.crypto.subtle.sign(x0,x1,x2),
      _796: x0 => x0.privateKey,
      _803: x0 => x0.d,
      _814: x0 => x0.x,
      _844: (x0,x1) => { x0.onerror = x1 },
      _846: (x0,x1) => { x0.onload = x1 },
      _848: (x0,x1) => { x0.ontimeout = x1 },
      _858: (x0,x1) => { x0.timeout = x1 },
      _863: x0 => x0.status,
      _866: (x0,x1) => { x0.responseType = x1 },
      _867: x0 => x0.response,
      _868: x0 => x0.responseText,
      _897: x0 => x0.length,
      _911: (x0,x1) => { x0.title = x1 },
      _926: (x0,x1) => { x0.draggable = x1 },
      _932: (x0,x1) => { x0.innerText = x1 },
      _942: x0 => x0.style,
      _1136: x0 => x0.isContentEditable,
      _1139: x0 => x0.dataset,
      _1145: (x0,x1) => { x0.tabIndex = x1 },
      _1146: (x0,x1) => x0[x1],
      _1147: (x0,x1,x2) => { x0[x1] = x2 },
      _1195: x0 => x0.content,
      _1299: (x0,x1) => { x0.target = x1 },
      _1301: (x0,x1) => { x0.download = x1 },
      _1305: (x0,x1) => { x0.rel = x1 },
      _1312: (x0,x1) => { x0.text = x1 },
      _1326: (x0,x1) => { x0.href = x1 },
      _1371: (x0,x1) => { x0.alt = x1 },
      _1373: (x0,x1) => { x0.src = x1 },
      _1518: (x0,x1) => { x0.playsInline = x1 },
      _1546: (x0,x1) => { x0.src = x1 },
      _1548: (x0,x1) => { x0.srcObject = x1 },
      _1572: (x0,x1) => { x0.autoplay = x1 },
      _1576: (x0,x1) => { x0.controls = x1 },
      _1580: (x0,x1) => { x0.muted = x1 },
      _1854: (x0,x1) => { x0.htmlFor = x1 },
      _1866: (x0,x1) => { x0.accept = x1 },
      _1873: x0 => x0.checked,
      _1874: (x0,x1) => { x0.checked = x1 },
      _1878: (x0,x1) => { x0.disabled = x1 },
      _1880: x0 => x0.files,
      _1898: (x0,x1) => { x0.max = x1 },
      _1902: (x0,x1) => { x0.min = x1 },
      _1906: (x0,x1) => { x0.multiple = x1 },
      _1907: x0 => x0.name,
      _1908: (x0,x1) => { x0.name = x1 },
      _1912: (x0,x1) => { x0.placeholder = x1 },
      _1913: x0 => x0.readOnly,
      _1914: (x0,x1) => { x0.readOnly = x1 },
      _1916: (x0,x1) => { x0.required = x1 },
      _1922: (x0,x1) => { x0.step = x1 },
      _1923: x0 => x0.type,
      _1924: (x0,x1) => { x0.type = x1 },
      _1927: x0 => x0.value,
      _1928: (x0,x1) => { x0.value = x1 },
      _1939: x0 => x0.selectionStart,
      _1962: (x0,x1) => { x0.disabled = x1 },
      _1977: (x0,x1) => { x0.type = x1 },
      _2000: (x0,x1) => { x0.disabled = x1 },
      _2011: x0 => x0.options,
      _2015: x0 => x0.selectedIndex,
      _2016: (x0,x1) => { x0.selectedIndex = x1 },
      _2017: x0 => x0.value,
      _2018: (x0,x1) => { x0.value = x1 },
      _2032: (x0,x1) => { x0.label = x1 },
      _2036: (x0,x1) => { x0.selected = x1 },
      _2037: x0 => x0.value,
      _2038: (x0,x1) => { x0.value = x1 },
      _2040: (x0,x1) => { x0.text = x1 },
      _2064: (x0,x1) => { x0.placeholder = x1 },
      _2070: (x0,x1) => { x0.rows = x1 },
      _2076: x0 => x0.value,
      _2077: (x0,x1) => { x0.value = x1 },
      _2199: x0 => x0.content,
      _2219: x0 => x0.width,
      _2220: (x0,x1) => { x0.width = x1 },
      _2221: x0 => x0.height,
      _2222: (x0,x1) => { x0.height = x1 },
      _2609: (x0,x1) => { x0.dropEffect = x1 },
      _2611: (x0,x1) => { x0.effectAllowed = x1 },
      _2626: x0 => x0.dataTransfer,
      _2630: () => globalThis.window,
      _2667: x0 => x0.location,
      _2686: x0 => x0.navigator,
      _2950: x0 => x0.localStorage,
      _2957: (x0,x1) => { x0.href = x1 },
      _2958: x0 => x0.origin,
      _2963: x0 => x0.hostname,
      _2967: x0 => x0.pathname,
      _3051: x0 => x0.clipboard,
      _3056: x0 => x0.mediaDevices,
      _3123: x0 => x0.data,
      _3170: (x0,x1) => { x0.onmessage = x1 },
      _3495: x0 => x0.readyState,
      _3504: x0 => x0.protocol,
      _3508: (x0,x1) => { x0.binaryType = x1 },
      _3511: x0 => x0.code,
      _3512: x0 => x0.reason,
      _3572: x0 => x0.signalingState,
      _3575: x0 => x0.connectionState,
      _3580: (x0,x1) => { x0.onicecandidate = x1 },
      _3590: (x0,x1) => { x0.onconnectionstatechange = x1 },
      _3594: (x0,x1) => { x0.ontrack = x1 },
      _3602: x0 => x0.type,
      _3604: x0 => x0.sdp,
      _3612: x0 => x0.candidate,
      _3613: x0 => x0.sdpMid,
      _3614: x0 => x0.sdpMLineIndex,
      _3636: x0 => x0.candidate,
      _3814: x0 => x0.streams,
      _5173: x0 => x0.target,
      _5220: x0 => x0.length,
      _5222: x0 => x0.length,
      _5226: (x0,x1) => { x0.childList = x1 },
      _5232: (x0,x1) => { x0.subtree = x1 },
      _5257: x0 => x0.nodeType,
      _5260: x0 => x0.isConnected,
      _5262: x0 => x0.parentNode,
      _5263: x0 => x0.parentElement,
      _5264: x0 => x0.childNodes,
      _5265: x0 => x0.firstChild,
      _5268: x0 => x0.nextSibling,
      _5269: x0 => x0.nodeValue,
      _5271: x0 => x0.textContent,
      _5272: (x0,x1) => { x0.textContent = x1 },
      _5276: () => globalThis.document,
      _5333: x0 => x0.documentElement,
      _5354: x0 => x0.body,
      _5356: x0 => x0.head,
      _5367: x0 => x0.hidden,
      _5397: x0 => x0.activeElement,
      _5678: x0 => x0.tagName,
      _5680: (x0,x1) => { x0.id = x1 },
      _5681: x0 => x0.className,
      _5682: (x0,x1) => { x0.className = x1 },
      _5683: x0 => x0.classList,
      _5686: x0 => x0.attributes,
      _5690: (x0,x1) => { x0.scrollTop = x1 },
      _5693: x0 => x0.scrollWidth,
      _5694: x0 => x0.scrollHeight,
      _5697: x0 => x0.clientWidth,
      _5698: x0 => x0.clientHeight,
      _5703: x0 => x0.innerHTML,
      _5704: (x0,x1) => { x0.innerHTML = x1 },
      _5705: x0 => x0.outerHTML,
      _5707: x0 => x0.children,
      _5711: x0 => x0.previousElementSibling,
      _5712: x0 => x0.nextElementSibling,
      _5813: x0 => x0.length,
      _5817: x0 => x0.name,
      _5818: x0 => x0.value,
      _5831: x0 => x0.data,
      _5832: (x0,x1) => { x0.data = x1 },
      _6008: x0 => x0.clientX,
      _6009: x0 => x0.clientY,
      _6010: x0 => x0.ctrlKey,
      _6011: x0 => x0.shiftKey,
      _6013: x0 => x0.metaKey,
      _6014: x0 => x0.button,
      _6075: x0 => x0.deltaY,
      _6107: x0 => x0.key,
      _6110: x0 => x0.ctrlKey,
      _6111: x0 => x0.shiftKey,
      _6112: x0 => x0.altKey,
      _6113: x0 => x0.metaKey,
      _6467: x0 => x0.style,
      _7203: x0 => x0.type,
      _7209: x0 => x0.name,
      _7215: x0 => x0.length,
      _7222: x0 => x0.result,
      _7721: x0 => x0.ok,
      _8525: (x0,x1) => { x0.enabled = x1 },
      _9734: (x0,x1) => { x0.cssText = x1 },
      _9742: (x0,x1) => { x0.alignItems = x1 },
      _9790: (x0,x1) => { x0.background = x1 },
      _9798: (x0,x1) => { x0.backgroundColor = x1 },
      _10040: (x0,x1) => { x0.color = x1 },
      _10112: (x0,x1) => { x0.cursor = x1 },
      _10121: x0 => x0.display,
      _10122: (x0,x1) => { x0.display = x1 },
      _10154: (x0,x1) => { x0.flex = x1 },
      _10158: (x0,x1) => { x0.flexDirection = x1 },
      _10166: (x0,x1) => { x0.flexWrap = x1 },
      _10186: (x0,x1) => { x0.fontFamily = x1 },
      _10198: (x0,x1) => { x0.fontSize = x1 },
      _10244: (x0,x1) => { x0.gap = x1 },
      _10286: (x0,x1) => { x0.height = x1 },
      _10318: (x0,x1) => { x0.inset = x1 },
      _10336: (x0,x1) => { x0.justifyContent = x1 },
      _10342: (x0,x1) => { x0.left = x1 },
      _10354: (x0,x1) => { x0.lineHeight = x1 },
      _10372: (x0,x1) => { x0.margin = x1 },
      _10380: (x0,x1) => { x0.marginBottom = x1 },
      _10394: (x0,x1) => { x0.marginTop = x1 },
      _10458: (x0,x1) => { x0.maxWidth = x1 },
      _10462: (x0,x1) => { x0.minHeight = x1 },
      _10468: (x0,x1) => { x0.minWidth = x1 },
      _10480: (x0,x1) => { x0.objectFit = x1 },
      _10498: (x0,x1) => { x0.opacity = x1 },
      _10504: (x0,x1) => { x0.outline = x1 },
      _10508: (x0,x1) => { x0.outlineOffset = x1 },
      _10514: (x0,x1) => { x0.overflow = x1 },
      _10548: (x0,x1) => { x0.overflowY = x1 },
      _10562: (x0,x1) => { x0.padding = x1 },
      _10612: (x0,x1) => { x0.position = x1 },
      _10838: (x0,x1) => { x0.textDecoration = x1 },
      _10904: (x0,x1) => { x0.top = x1 },
      _10908: (x0,x1) => { x0.transform = x1 },
      _10912: (x0,x1) => { x0.transformOrigin = x1 },
      _10916: (x0,x1) => { x0.transition = x1 },
      _10932: (x0,x1) => { x0.userSelect = x1 },
      _10950: (x0,x1) => { x0.visibility = x1 },
      _10968: (x0,x1) => { x0.whiteSpace = x1 },
      _10976: (x0,x1) => { x0.width = x1 },
      _11679: x0 => x0.top,
      _11682: x0 => x0.left,
      _11689: x0 => x0.width,
      _11691: x0 => x0.height,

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
