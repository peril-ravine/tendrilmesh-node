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
      _296: (x0,x1) => x0.add(x1),
      _297: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _298: (x0,x1) => x0.appendChild(x1),
      _299: (x0,x1) => x0.getContext(x1),
      _300: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._300(f,arguments.length,x0) }),
      _301: (x0,x1) => x0.requestAnimationFrame(x1),
      _302: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._302(f,arguments.length,x0) }),
      _303: (x0,x1) => x0.cancelAnimationFrame(x1),
      _304: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _305: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._305(f,arguments.length,x0) }),
      _306: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _307: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._307(f,arguments.length,x0) }),
      _308: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._308(f,arguments.length,x0) }),
      _309: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._309(f,arguments.length,x0) }),
      _310: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._310(f,arguments.length,x0) }),
      _311: (x0,x1,x2) => x0.toggle(x1,x2),
      _312: (x0,x1) => x0.removeAttribute(x1),
      _313: (x0,x1) => x0.toggle(x1),
      _314: (x0,x1) => x0.contains(x1),
      _315: (x0,x1) => x0.append(x1),
      _316: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _317: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _318: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _319: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _320: x0 => x0.save(),
      _321: x0 => x0.beginPath(),
      _322: (x0,x1,x2) => x0.moveTo(x1,x2),
      _323: (x0,x1,x2) => x0.lineTo(x1,x2),
      _324: x0 => x0.closePath(),
      _325: x0 => x0.clip(),
      _326: x0 => x0.restore(),
      _327: x0 => x0.stroke(),
      _328: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _329: x0 => x0.remove(),
      _330: (x0,x1) => x0.hasAttribute(x1),
      _331: (x0,x1) => x0.remove(x1),
      _332: (x0,x1) => x0.measureText(x1),
      _333: x0 => x0.fill(),
      _334: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _335: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _336: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _337: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _338: x0 => x0.focus(),
      _339: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _340: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._340(f,arguments.length,x0) }),
      _341: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._341(f,arguments.length,x0) }),
      _343: (x0,x1) => x0.createTextNode(x1),
      _344: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._344(f,arguments.length,x0) }),
      _345: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._345(f,arguments.length,x0) }),
      _346: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._346(f,arguments.length,x0) }),
      _347: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._347(f,arguments.length,x0) }),
      _348: x0 => x0.now(),
      _349: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _351: (x0,x1) => x0.querySelectorAll(x1),
      _352: (x0,x1) => x0.item(x1),
      _353: (x0,x1) => x0.contains(x1),
      _354: (x0,x1) => x0.item(x1),
      _355: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _356: x0 => x0.reset(),
      _357: (x0,x1) => x0.removeChild(x1),
      _358: (x0,x1) => x0.querySelector(x1),
      _359: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._359(f,arguments.length,x0) }),
      _360: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _361: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._361(f,arguments.length,x0) }),
      _362: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._362(f,arguments.length,x0) }),
      _363: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._363(f,arguments.length,x0) }),
      _364: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._364(f,arguments.length,x0) }),
      _365: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._365(f,arguments.length,x0) }),
      _366: (x0,x1) => x0.getAttribute(x1),
      _367: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._367(f,arguments.length,x0) }),
      _368: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._368(f,arguments.length,x0) }),
      _369: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._369(f,arguments.length,x0) }),
      _370: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._370(f,arguments.length,x0) }),
      _371: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._371(f,arguments.length,x0) }),
      _372: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._372(f,arguments.length,x0) }),
      _373: (x0,x1) => x0.closest(x1),
      _374: (x0,x1,x2) => x0.prompt(x1,x2),
      _375: (x0,x1) => x0.item(x1),
      _376: (x0,x1) => ({method: x0,headers: x1}),
      _377: (x0,x1,x2) => x0.fetch(x1,x2),
      _378: x0 => x0.blob(),
      _379: x0 => globalThis.URL.createObjectURL(x0),
      _380: x0 => x0.click(),
      _381: x0 => globalThis.URL.revokeObjectURL(x0),
      _382: (x0,x1) => x0.confirm(x1),
      _383: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._383(f,arguments.length,x0) }),
      _384: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._384(f,arguments.length,x0) }),
      _385: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._385(f,arguments.length,x0) }),
      _386: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._386(f,arguments.length,x0) }),
      _387: x0 => ({bubbles: x0}),
      _388: (x0,x1) => new Event(x0,x1),
      _389: (x0,x1) => x0.dispatchEvent(x1),
      _390: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._390(f,arguments.length,x0) }),
      _391: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._391(f,arguments.length,x0) }),
      _392: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._392(f,arguments.length,x0) }),
      _393: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._393(f,arguments.length,x0) }),
      _394: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._394(f,arguments.length,x0) }),
      _395: (x0,x1,x2) => x0.setData(x1,x2),
      _396: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._396(f,arguments.length,x0) }),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (x0,x1) => x0.getData(x1),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: x0 => x0.getBoundingClientRect(),
      _402: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._402(f,arguments.length,x0) }),
      _403: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._403(f,arguments.length,x0) }),
      _404: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._404(f,arguments.length,x0) }),
      _405: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._405(f,arguments.length,x0) }),
      _406: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._406(f,arguments.length,x0) }),
      _407: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._407(f,arguments.length,x0) }),
      _408: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._408(f,arguments.length,x0) }),
      _409: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._409(f,arguments.length,x0) }),
      _410: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._410(f,arguments.length,x0) }),
      _411: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._411(f,arguments.length,x0) }),
      _415: (x0,x1) => x0.item(x1),
      _416: x0 => new BroadcastChannel(x0),
      _417: (x0,x1) => x0.getElementById(x1),
      _436: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._436(f,arguments.length,x0) }),
      _437: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._437(f,arguments.length,x0) }),
      _438: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._438(f,arguments.length,x0) }),
      _439: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._439(f,arguments.length,x0) }),
      _440: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._440(f,arguments.length,x0) }),
      _441: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._441(f,arguments.length,x0) }),
      _442: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._442(f,arguments.length,x0) }),
      _443: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._443(f,arguments.length,x0) }),
      _444: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._444(f,arguments.length,x0) }),
      _445: (x0,x1) => x0.postMessage(x1),
      _447: (x0,x1) => x0.removeItem(x1),
      _448: () => new FileReader(),
      _449: (x0,x1) => x0.readAsText(x1),
      _450: (x0,x1) => x0.querySelectorAll(x1),
      _451: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._451(f,arguments.length,x0) }),
      _452: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._452(f,arguments.length,x0) }),
      _453: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._453(f,arguments.length,x0) }),
      _454: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._454(f,arguments.length,x0) }),
      _455: (x0,x1) => x0.writeText(x1),
      _456: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._456(f,arguments.length,x0) }),
      _457: x0 => x0.print(),
      _458: (x0,x1,x2) => x0.open(x1,x2),
      _459: (x0,x1) => x0.replaceWith(x1),
      _460: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._460(f,arguments.length,x0) }),
      _461: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._461(f,arguments.length,x0) }),
      _462: x0 => x0.disconnect(),
      _463: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._463(f,arguments.length,x0) }),
      _464: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._464(f,arguments.length,x0,x1) }),
      _465: x0 => new MutationObserver(x0),
      _466: (x0,x1) => ({childList: x0,subtree: x1}),
      _467: (x0,x1,x2) => x0.observe(x1,x2),
      _484: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._484(f,arguments.length,x0,x1) }),
      _485: () => ({}),
      _522: (x0,x1) => x0.setLineDash(x1),
      _523: (x0,x1,x2) => x0.translate(x1,x2),
      _524: (x0,x1) => x0.rotate(x1),
      _556: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._556(f,arguments.length,x0) }),
      _557: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._557(f,arguments.length,x0) }),
      _558: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._558(f,arguments.length,x0) }),
      _559: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._559(f,arguments.length,x0) }),
      _560: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._560(f,arguments.length,x0) }),
      _561: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._561(f,arguments.length,x0) }),
      _562: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._562(f,arguments.length,x0) }),
      _563: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._563(f,arguments.length,x0) }),
      _564: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._564(f,arguments.length,x0) }),
      _565: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._565(f,arguments.length,x0) }),
      _583: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._583(f,arguments.length,x0) }),
      _584: (x0,x1) => x0.alert(x1),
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
      _606: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._606(f,arguments.length,x0) }),
      _607: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._607(f,arguments.length,x0) }),
      _608: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._608(f,arguments.length,x0) }),
      _609: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._609(f,arguments.length,x0) }),
      _610: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._610(f,arguments.length,x0) }),
      _611: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._611(f,arguments.length,x0) }),
      _612: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._612(f,arguments.length,x0) }),
      _613: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._613(f,arguments.length,x0) }),
      _614: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._614(f,arguments.length,x0) }),
      _615: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._615(f,arguments.length,x0) }),
      _616: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._616(f,arguments.length,x0) }),
      _617: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._617(f,arguments.length,x0) }),
      _618: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._618(f,arguments.length,x0) }),
      _619: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._619(f,arguments.length,x0) }),
      _620: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._620(f,arguments.length,x0) }),
      _621: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._621(f,arguments.length,x0) }),
      _622: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._622(f,arguments.length,x0) }),
      _623: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._623(f,arguments.length,x0) }),
      _624: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._624(f,arguments.length,x0) }),
      _625: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._625(f,arguments.length,x0) }),
      _626: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._626(f,arguments.length,x0) }),
      _627: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._627(f,arguments.length,x0) }),
      _628: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._628(f,arguments.length,x0) }),
      _629: (x0,x1,x2) => x0.open(x1,x2),
      _630: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._630(f,arguments.length,x0) }),
      _631: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._631(f,arguments.length,x0) }),
      _633: (x0,x1,x2) => x0.createElementNS(x1,x2),
      _673: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._673(f,arguments.length,x0) }),
      _674: (x0,x1) => x0.cloneNode(x1),
      _675: x0 => x0.decode(),
      _676: (x0,x1,x2,x3,x4,x5) => x0.drawImage(x1,x2,x3,x4,x5),
      _677: (x0,x1) => x0.toDataURL(x1),
      _678: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._678(f,arguments.length,x0) }),
      _679: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._679(f,arguments.length,x0) }),
      _680: x0 => ({passive: x0}),
      _681: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._681(f,arguments.length,x0) }),
      _682: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._682(f,arguments.length,x0) }),
      _683: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._683(f,arguments.length,x0) }),
      _684: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._684(f,arguments.length,x0) }),
      _685: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._685(f,arguments.length,x0) }),
      _686: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._686(f,arguments.length,x0) }),
      _687: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._687(f,arguments.length,x0) }),
      _688: () => new FormData(),
      _689: (x0,x1,x2) => x0.append(x1,x2),
      _690: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._690(f,arguments.length,x0) }),
      _691: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._691(f,arguments.length,x0) }),
      _692: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._692(f,arguments.length,x0) }),
      _696: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._696(f,arguments.length,x0) }),
      _697: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._697(f,arguments.length,x0) }),
      _698: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._698(f,arguments.length,x0) }),
      _700: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _701: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._701(f,arguments.length,x0) }),
      _702: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._702(f,arguments.length,x0) }),
      _703: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._703(f,arguments.length,x0) }),
      _704: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._704(f,arguments.length,x0) }),
      _705: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
      _706: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._706(f,arguments.length,x0) }),
      _707: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._707(f,arguments.length,x0) }),
      _712: (x0,x1) => x0.querySelectorAll(x1),
      _717: o => o instanceof Array,
      _720: (a, l) => a.length = l,
      _723: (a, s) => a.join(s),
      _726: (a, b) => a == b ? 0 : (a > b ? 1 : -1),
      _727: a => a.length,
      _728: (a, l) => a.length = l,
      _729: (a, i) => a[i],
      _730: (a, i, v) => a[i] = v,
      _732: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _735: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _736: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _737: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _738: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _739: o => o instanceof Uint8ClampedArray,
      _740: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _741: o => o instanceof Uint16Array,
      _742: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _743: o => o instanceof Int16Array,
      _744: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _745: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _746: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _747: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _748: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _751: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _752: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _753: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _754: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _755: (a, i) => a.push(i),
      _756: (t, s) => t.set(s),
      _758: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _760: o => o.buffer,
      _761: o => o.byteOffset,
      _762: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _763: (b, o) => new DataView(b, o),
      _764: (b, o, l) => new DataView(b, o, l),
      _765: Function.prototype.call.bind(DataView.prototype.getUint8),
      _766: Function.prototype.call.bind(DataView.prototype.setUint8),
      _767: Function.prototype.call.bind(DataView.prototype.getInt8),
      _768: Function.prototype.call.bind(DataView.prototype.setInt8),
      _769: Function.prototype.call.bind(DataView.prototype.getUint16),
      _770: Function.prototype.call.bind(DataView.prototype.setUint16),
      _771: Function.prototype.call.bind(DataView.prototype.getInt16),
      _772: Function.prototype.call.bind(DataView.prototype.setInt16),
      _773: Function.prototype.call.bind(DataView.prototype.getUint32),
      _774: Function.prototype.call.bind(DataView.prototype.setUint32),
      _775: Function.prototype.call.bind(DataView.prototype.getInt32),
      _776: Function.prototype.call.bind(DataView.prototype.setInt32),
      _781: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _782: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _783: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _784: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _785: Function.prototype.call.bind(Number.prototype.toString),
      _786: Function.prototype.call.bind(BigInt.prototype.toString),
      _787: Function.prototype.call.bind(Number.prototype.toString),
      _788: (d, digits) => d.toFixed(digits),
      _791: (d, precision) => d.toPrecision(precision),
      _823: (x0,x1) => { x0.onerror = x1 },
      _825: (x0,x1) => { x0.onload = x1 },
      _827: (x0,x1) => { x0.ontimeout = x1 },
      _837: (x0,x1) => { x0.timeout = x1 },
      _842: x0 => x0.status,
      _847: x0 => x0.responseText,
      _876: x0 => x0.length,
      _890: (x0,x1) => { x0.title = x1 },
      _911: (x0,x1) => { x0.innerText = x1 },
      _921: x0 => x0.style,
      _1115: x0 => x0.isContentEditable,
      _1118: x0 => x0.dataset,
      _1124: (x0,x1) => { x0.tabIndex = x1 },
      _1125: (x0,x1) => x0[x1],
      _1126: (x0,x1,x2) => { x0[x1] = x2 },
      _1174: x0 => x0.content,
      _1278: (x0,x1) => { x0.target = x1 },
      _1280: (x0,x1) => { x0.download = x1 },
      _1284: (x0,x1) => { x0.rel = x1 },
      _1291: (x0,x1) => { x0.text = x1 },
      _1305: (x0,x1) => { x0.href = x1 },
      _1350: (x0,x1) => { x0.alt = x1 },
      _1352: (x0,x1) => { x0.src = x1 },
      _1497: (x0,x1) => { x0.playsInline = x1 },
      _1525: (x0,x1) => { x0.src = x1 },
      _1527: (x0,x1) => { x0.srcObject = x1 },
      _1551: (x0,x1) => { x0.autoplay = x1 },
      _1555: (x0,x1) => { x0.controls = x1 },
      _1559: (x0,x1) => { x0.muted = x1 },
      _1833: (x0,x1) => { x0.htmlFor = x1 },
      _1845: (x0,x1) => { x0.accept = x1 },
      _1849: (x0,x1) => { x0.autocomplete = x1 },
      _1852: x0 => x0.checked,
      _1853: (x0,x1) => { x0.checked = x1 },
      _1857: (x0,x1) => { x0.disabled = x1 },
      _1859: x0 => x0.files,
      _1877: (x0,x1) => { x0.max = x1 },
      _1879: (x0,x1) => { x0.maxLength = x1 },
      _1881: (x0,x1) => { x0.min = x1 },
      _1885: (x0,x1) => { x0.multiple = x1 },
      _1886: x0 => x0.name,
      _1887: (x0,x1) => { x0.name = x1 },
      _1891: (x0,x1) => { x0.placeholder = x1 },
      _1892: x0 => x0.readOnly,
      _1893: (x0,x1) => { x0.readOnly = x1 },
      _1895: (x0,x1) => { x0.required = x1 },
      _1901: (x0,x1) => { x0.step = x1 },
      _1902: x0 => x0.type,
      _1903: (x0,x1) => { x0.type = x1 },
      _1906: x0 => x0.value,
      _1907: (x0,x1) => { x0.value = x1 },
      _1918: x0 => x0.selectionStart,
      _1941: (x0,x1) => { x0.disabled = x1 },
      _1956: (x0,x1) => { x0.type = x1 },
      _1979: (x0,x1) => { x0.disabled = x1 },
      _1990: x0 => x0.options,
      _1994: x0 => x0.selectedIndex,
      _1995: (x0,x1) => { x0.selectedIndex = x1 },
      _1996: x0 => x0.value,
      _1997: (x0,x1) => { x0.value = x1 },
      _2011: (x0,x1) => { x0.label = x1 },
      _2015: (x0,x1) => { x0.selected = x1 },
      _2016: x0 => x0.value,
      _2017: (x0,x1) => { x0.value = x1 },
      _2019: (x0,x1) => { x0.text = x1 },
      _2043: (x0,x1) => { x0.placeholder = x1 },
      _2049: (x0,x1) => { x0.rows = x1 },
      _2055: x0 => x0.value,
      _2056: (x0,x1) => { x0.value = x1 },
      _2142: x0 => x0.open,
      _2178: x0 => x0.content,
      _2198: x0 => x0.width,
      _2199: (x0,x1) => { x0.width = x1 },
      _2200: x0 => x0.height,
      _2201: (x0,x1) => { x0.height = x1 },
      _2238: (x0,x1) => { x0.globalAlpha = x1 },
      _2246: (x0,x1) => { x0.strokeStyle = x1 },
      _2248: (x0,x1) => { x0.fillStyle = x1 },
      _2260: (x0,x1) => { x0.lineWidth = x1 },
      _2262: (x0,x1) => { x0.lineCap = x1 },
      _2270: (x0,x1) => { x0.font = x1 },
      _2272: (x0,x1) => { x0.textAlign = x1 },
      _2274: (x0,x1) => { x0.textBaseline = x1 },
      _2290: x0 => x0.width,
      _2578: (x0,x1) => { x0.dropEffect = x1 },
      _2580: (x0,x1) => { x0.effectAllowed = x1 },
      _2595: x0 => x0.dataTransfer,
      _2599: () => globalThis.window,
      _2636: x0 => x0.location,
      _2655: x0 => x0.navigator,
      _2671: x0 => x0.devicePixelRatio,
      _2914: x0 => x0.performance,
      _2919: x0 => x0.localStorage,
      _2927: (x0,x1) => { x0.href = x1 },
      _2928: x0 => x0.origin,
      _2937: x0 => x0.pathname,
      _3021: x0 => x0.clipboard,
      _3026: x0 => x0.mediaDevices,
      _3093: x0 => x0.data,
      _3140: (x0,x1) => { x0.onmessage = x1 },
      _3465: x0 => x0.readyState,
      _3474: x0 => x0.protocol,
      _3478: (x0,x1) => { x0.binaryType = x1 },
      _3481: x0 => x0.code,
      _3482: x0 => x0.reason,
      _3542: x0 => x0.signalingState,
      _3545: x0 => x0.connectionState,
      _3550: (x0,x1) => { x0.onicecandidate = x1 },
      _3560: (x0,x1) => { x0.onconnectionstatechange = x1 },
      _3564: (x0,x1) => { x0.ontrack = x1 },
      _3572: x0 => x0.type,
      _3574: x0 => x0.sdp,
      _3605: x0 => x0.candidate,
      _3783: x0 => x0.streams,
      _5142: x0 => x0.target,
      _5190: x0 => x0.length,
      _5192: x0 => x0.length,
      _5196: (x0,x1) => { x0.childList = x1 },
      _5202: (x0,x1) => { x0.subtree = x1 },
      _5227: x0 => x0.nodeType,
      _5230: x0 => x0.isConnected,
      _5232: x0 => x0.parentNode,
      _5233: x0 => x0.parentElement,
      _5234: x0 => x0.childNodes,
      _5235: x0 => x0.firstChild,
      _5238: x0 => x0.nextSibling,
      _5239: x0 => x0.nodeValue,
      _5241: x0 => x0.textContent,
      _5242: (x0,x1) => { x0.textContent = x1 },
      _5246: () => globalThis.document,
      _5303: x0 => x0.documentElement,
      _5324: x0 => x0.body,
      _5326: x0 => x0.head,
      _5337: x0 => x0.hidden,
      _5367: x0 => x0.activeElement,
      _5646: x0 => x0.tagName,
      _5648: (x0,x1) => { x0.id = x1 },
      _5649: x0 => x0.className,
      _5650: (x0,x1) => { x0.className = x1 },
      _5651: x0 => x0.classList,
      _5654: x0 => x0.attributes,
      _5657: x0 => x0.scrollTop,
      _5658: (x0,x1) => { x0.scrollTop = x1 },
      _5661: x0 => x0.scrollWidth,
      _5662: x0 => x0.scrollHeight,
      _5665: x0 => x0.clientWidth,
      _5666: x0 => x0.clientHeight,
      _5671: x0 => x0.innerHTML,
      _5672: (x0,x1) => { x0.innerHTML = x1 },
      _5673: x0 => x0.outerHTML,
      _5675: x0 => x0.children,
      _5679: x0 => x0.previousElementSibling,
      _5680: x0 => x0.nextElementSibling,
      _5781: x0 => x0.length,
      _5785: x0 => x0.name,
      _5786: x0 => x0.value,
      _5799: x0 => x0.data,
      _5800: (x0,x1) => { x0.data = x1 },
      _5976: x0 => x0.clientX,
      _5977: x0 => x0.clientY,
      _5978: x0 => x0.ctrlKey,
      _5979: x0 => x0.shiftKey,
      _5981: x0 => x0.metaKey,
      _5982: x0 => x0.button,
      _6043: x0 => x0.deltaY,
      _6075: x0 => x0.key,
      _6076: x0 => x0.code,
      _6078: x0 => x0.ctrlKey,
      _6079: x0 => x0.shiftKey,
      _6080: x0 => x0.altKey,
      _6081: x0 => x0.metaKey,
      _6435: x0 => x0.style,
      _7173: x0 => x0.type,
      _7186: x0 => x0.length,
      _7193: x0 => x0.result,
      _7693: x0 => x0.ok,
      _8497: (x0,x1) => { x0.enabled = x1 },
      _9705: (x0,x1) => { x0.cssText = x1 },
      _9713: (x0,x1) => { x0.alignItems = x1 },
      _9761: (x0,x1) => { x0.background = x1 },
      _9769: (x0,x1) => { x0.backgroundColor = x1 },
      _10011: (x0,x1) => { x0.color = x1 },
      _10083: (x0,x1) => { x0.cursor = x1 },
      _10092: x0 => x0.display,
      _10093: (x0,x1) => { x0.display = x1 },
      _10125: (x0,x1) => { x0.flex = x1 },
      _10129: (x0,x1) => { x0.flexDirection = x1 },
      _10135: (x0,x1) => { x0.flexShrink = x1 },
      _10157: (x0,x1) => { x0.fontFamily = x1 },
      _10169: (x0,x1) => { x0.fontSize = x1 },
      _10257: (x0,x1) => { x0.height = x1 },
      _10289: (x0,x1) => { x0.inset = x1 },
      _10307: (x0,x1) => { x0.justifyContent = x1 },
      _10313: (x0,x1) => { x0.left = x1 },
      _10325: (x0,x1) => { x0.lineHeight = x1 },
      _10343: (x0,x1) => { x0.margin = x1 },
      _10423: (x0,x1) => { x0.maxHeight = x1 },
      _10429: (x0,x1) => { x0.maxWidth = x1 },
      _10433: (x0,x1) => { x0.minHeight = x1 },
      _10439: (x0,x1) => { x0.minWidth = x1 },
      _10451: (x0,x1) => { x0.objectFit = x1 },
      _10469: (x0,x1) => { x0.opacity = x1 },
      _10475: (x0,x1) => { x0.outline = x1 },
      _10479: (x0,x1) => { x0.outlineOffset = x1 },
      _10485: (x0,x1) => { x0.overflow = x1 },
      _10519: (x0,x1) => { x0.overflowY = x1 },
      _10533: (x0,x1) => { x0.padding = x1 },
      _10583: (x0,x1) => { x0.position = x1 },
      _10875: (x0,x1) => { x0.top = x1 },
      _10879: (x0,x1) => { x0.transform = x1 },
      _10883: (x0,x1) => { x0.transformOrigin = x1 },
      _10887: (x0,x1) => { x0.transition = x1 },
      _10903: (x0,x1) => { x0.userSelect = x1 },
      _10921: (x0,x1) => { x0.visibility = x1 },
      _10939: (x0,x1) => { x0.whiteSpace = x1 },
      _10947: (x0,x1) => { x0.width = x1 },
      _11650: x0 => x0.top,
      _11653: x0 => x0.left,
      _11660: x0 => x0.width,
      _11662: x0 => x0.height,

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
