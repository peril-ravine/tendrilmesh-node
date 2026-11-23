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
      _247: (x0,x1) => x0.querySelector(x1),
      _248: (x0,x1) => x0.createElement(x1),
      _249: (x0,x1) => x0.appendChild(x1),
      _250: (x0,x1) => x0.getElementById(x1),
      _251: x0 => x0.remove(),
      _252: (x0,x1) => x0.append(x1),
      _253: x0 => x0.reload(),
      _254: (x0,x1) => x0.add(x1),
      _255: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._255(f,arguments.length,x0) }),
      _256: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _257: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._257(f,arguments.length,x0) }),
      _258: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._258(f,arguments.length,x0) }),
      _259: x0 => x0.preventDefault(),
      _260: (x0,x1) => x0.getContext(x1),
      _261: (x0,x1) => x0.createTextNode(x1),
      _262: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._262(f,arguments.length,x0) }),
      _263: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._263(f,arguments.length,x0) }),
      _264: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._264(f,arguments.length,x0) }),
      _265: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._265(f,arguments.length,x0) }),
      _266: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _267: x0 => x0.focus(),
      _268: (x0,x1) => x0.remove(x1),
      _269: x0 => x0.now(),
      _270: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _271: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _272: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _273: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _274: x0 => x0.beginPath(),
      _275: (x0,x1,x2) => x0.moveTo(x1,x2),
      _276: (x0,x1,x2) => x0.lineTo(x1,x2),
      _277: x0 => x0.closePath(),
      _278: x0 => x0.fill(),
      _279: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _280: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _281: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _282: (x0,x1) => x0.measureText(x1),
      _283: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _284: x0 => x0.stroke(),
      _285: (x0,x1) => x0.getItem(x1),
      _286: (x0,x1,x2) => x0.setItem(x1,x2),
      _287: (x0,x1) => x0.querySelectorAll(x1),
      _288: (x0,x1) => x0.item(x1),
      _289: (x0,x1) => x0.getAttribute(x1),
      _290: (x0,x1,x2) => x0.toggle(x1,x2),
      _291: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _292: (x0,x1) => x0.closest(x1),
      _293: (x0,x1) => x0.querySelector(x1),
      _294: (x0,x1) => x0.item(x1),
      _295: (x0,x1) => x0.hasAttribute(x1),
      _296: (x0,x1,x2) => x0.prompt(x1,x2),
      _297: (x0,x1) => x0.item(x1),
      _298: (x0,x1) => ({method: x0,headers: x1}),
      _299: (x0,x1,x2) => x0.fetch(x1,x2),
      _300: x0 => x0.blob(),
      _301: x0 => globalThis.URL.createObjectURL(x0),
      _302: x0 => x0.click(),
      _303: x0 => globalThis.URL.revokeObjectURL(x0),
      _304: (x0,x1) => x0.confirm(x1),
      _305: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._305(f,arguments.length,x0) }),
      _306: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._306(f,arguments.length,x0) }),
      _307: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._307(f,arguments.length,x0) }),
      _308: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._308(f,arguments.length,x0) }),
      _309: x0 => ({bubbles: x0}),
      _310: (x0,x1) => new Event(x0,x1),
      _311: (x0,x1) => x0.dispatchEvent(x1),
      _312: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._312(f,arguments.length,x0) }),
      _313: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._313(f,arguments.length,x0) }),
      _314: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._314(f,arguments.length,x0) }),
      _315: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._315(f,arguments.length,x0) }),
      _316: (x0,x1,x2) => x0.setData(x1,x2),
      _317: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._317(f,arguments.length,x0) }),
      _318: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._318(f,arguments.length,x0) }),
      _319: (x0,x1) => x0.getData(x1),
      _320: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._320(f,arguments.length,x0) }),
      _321: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._321(f,arguments.length,x0) }),
      _322: x0 => x0.getBoundingClientRect(),
      _323: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._323(f,arguments.length,x0) }),
      _324: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _325: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._325(f,arguments.length,x0) }),
      _326: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._326(f,arguments.length,x0) }),
      _327: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._327(f,arguments.length,x0) }),
      _328: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._328(f,arguments.length,x0) }),
      _329: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._329(f,arguments.length,x0) }),
      _330: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._330(f,arguments.length,x0) }),
      _331: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._331(f,arguments.length,x0) }),
      _332: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._332(f,arguments.length,x0) }),
      _333: x0 => ({detail: x0}),
      _334: (x0,x1) => new CustomEvent(x0,x1),
      _335: x0 => new BroadcastChannel(x0),
      _336: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _337: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._337(f,arguments.length,x0) }),
      _338: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._338(f,arguments.length,x0) }),
      _339: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._339(f,arguments.length,x0) }),
      _340: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._340(f,arguments.length,x0) }),
      _341: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _342: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _343: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _344: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._344(f,arguments.length,x0) }),
      _345: x0 => x0.reset(),
      _346: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._346(f,arguments.length,x0) }),
      _347: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._347(f,arguments.length,x0) }),
      _348: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._348(f,arguments.length,x0) }),
      _349: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._349(f,arguments.length,x0) }),
      _350: (x0,x1) => x0.contains(x1),
      _351: (x0,x1) => x0.prompt(x1),
      _352: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._352(f,arguments.length,x0) }),
      _353: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._353(f,arguments.length,x0) }),
      _354: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._354(f,arguments.length,x0) }),
      _355: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._355(f,arguments.length,x0) }),
      _356: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._356(f,arguments.length,x0) }),
      _357: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._357(f,arguments.length,x0) }),
      _358: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._358(f,arguments.length,x0) }),
      _359: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._359(f,arguments.length,x0) }),
      _360: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._360(f,arguments.length,x0) }),
      _361: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._361(f,arguments.length,x0) }),
      _362: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._362(f,arguments.length,x0) }),
      _363: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._363(f,arguments.length,x0) }),
      _364: (x0,x1) => x0.removeItem(x1),
      _365: () => new XMLHttpRequest(),
      _366: (x0,x1,x2) => x0.open(x1,x2),
      _367: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _368: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._368(f,arguments.length,x0) }),
      _369: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._369(f,arguments.length,x0) }),
      _370: (x0,x1) => x0.send(x1),
      _371: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._371(f,arguments.length,x0) }),
      _372: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._372(f,arguments.length,x0) }),
      _373: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._373(f,arguments.length,x0) }),
      _374: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._374(f,arguments.length,x0) }),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._378(f,arguments.length,x0) }),
      _379: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._379(f,arguments.length,x0) }),
      _380: (x0,x1) => x0.removeChild(x1),
      _381: (x0,x1) => x0.postMessage(x1),
      _383: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._383(f,arguments.length,x0) }),
      _384: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._384(f,arguments.length,x0) }),
      _385: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._385(f,arguments.length,x0) }),
      _386: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._386(f,arguments.length,x0) }),
      _387: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._387(f,arguments.length,x0) }),
      _388: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._388(f,arguments.length,x0) }),
      _389: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._389(f,arguments.length,x0) }),
      _390: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._390(f,arguments.length,x0) }),
      _391: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._391(f,arguments.length,x0) }),
      _392: (x0,x1) => x0.alert(x1),
      _393: (x0,x1,x2) => x0.setProperty(x1,x2),
      _394: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._394(f,arguments.length,x0) }),
      _395: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._395(f,arguments.length,x0) }),
      _396: (x0,x1) => x0.requestAnimationFrame(x1),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (x0,x1) => x0.cancelAnimationFrame(x1),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._401(f,arguments.length,x0) }),
      _402: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._402(f,arguments.length,x0) }),
      _403: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._403(f,arguments.length,x0) }),
      _404: (x0,x1) => x0.removeAttribute(x1),
      _405: (x0,x1) => x0.toggle(x1),
      _406: x0 => x0.save(),
      _407: x0 => x0.clip(),
      _408: x0 => x0.restore(),
      _409: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _410: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._410(f,arguments.length,x0) }),
      _411: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._411(f,arguments.length,x0) }),
      _412: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._412(f,arguments.length,x0) }),
      _413: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._413(f,arguments.length,x0) }),
      _414: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._414(f,arguments.length,x0) }),
      _415: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._415(f,arguments.length,x0) }),
      _416: x0 => x0.print(),
      _417: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._417(f,arguments.length,x0) }),
      _418: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._418(f,arguments.length,x0) }),
      _419: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._419(f,arguments.length,x0) }),
      _420: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._420(f,arguments.length,x0) }),
      _421: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._421(f,arguments.length,x0) }),
      _422: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._422(f,arguments.length,x0) }),
      _423: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._423(f,arguments.length,x0) }),
      _424: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._424(f,arguments.length,x0) }),
      _425: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._425(f,arguments.length,x0) }),
      _426: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._426(f,arguments.length,x0) }),
      _427: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._427(f,arguments.length,x0) }),
      _428: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._428(f,arguments.length,x0) }),
      _429: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._429(f,arguments.length,x0) }),
      _430: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._430(f,arguments.length,x0) }),
      _431: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._431(f,arguments.length,x0) }),
      _432: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._432(f,arguments.length,x0) }),
      _433: (x0,x1) => x0.contains(x1),
      _434: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._434(f,arguments.length,x0) }),
      _435: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._435(f,arguments.length,x0) }),
      _436: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._436(f,arguments.length,x0) }),
      _437: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._437(f,arguments.length,x0) }),
      _438: (x0,x1) => x0.querySelectorAll(x1),
      _441: x0 => x0.send(),
      _443: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._443(f,arguments.length,x0) }),
      _444: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._444(f,arguments.length,x0) }),
      _445: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _446: (x0,x1,x2,x3) => x0.removeEventListener(x1,x2,x3),
      _448: x0 => x0.stopPropagation(),
      _451: (x0,x1) => new WebSocket(x0,x1),
      _452: (x0,x1) => x0.send(x1),
      _453: (x0,x1,x2) => x0.close(x1,x2),
      _455: x0 => x0.close(),
      _456: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._456(f,arguments.length,x0) }),
      _457: x0 => x0.disconnect(),
      _458: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._458(f,arguments.length,x0,x1) }),
      _459: x0 => new MutationObserver(x0),
      _460: () => ({}),
      _461: (x0,x1,x2) => x0.observe(x1,x2),
      _462: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._462(f,arguments.length,x0) }),
      _463: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._463(f,arguments.length,x0) }),
      _464: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._464(f,arguments.length,x0) }),
      _465: (x0,x1) => x0.setPointerCapture(x1),
      _466: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._466(f,arguments.length,x0) }),
      _467: (x0,x1) => x0.hasPointerCapture(x1),
      _468: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._468(f,arguments.length,x0) }),
      _469: (x0,x1) => x0.setLineDash(x1),
      _470: (x0,x1,x2) => x0.translate(x1,x2),
      _471: (x0,x1) => x0.rotate(x1),
      _472: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
      _473: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._473(f,arguments.length,x0) }),
      _474: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._474(f,arguments.length,x0) }),
      _475: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._475(f,arguments.length,x0) }),
      _479: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._479(f,arguments.length,x0) }),
      _480: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._480(f,arguments.length,x0) }),
      _481: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._481(f,arguments.length,x0) }),
      _482: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._482(f,arguments.length,x0) }),
      _483: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._483(f,arguments.length,x0) }),
      _484: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._484(f,arguments.length,x0) }),
      _485: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _486: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._486(f,arguments.length,x0) }),
      _487: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._487(f,arguments.length,x0) }),
      _488: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._488(f,arguments.length,x0) }),
      _489: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._489(f,arguments.length,x0) }),
      _490: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._490(f,arguments.length,x0) }),
      _491: (module,f) => finalizeWrapper(f, function() { return module.exports._491(f,arguments.length) }),
      _492: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _493: (module,f) => finalizeWrapper(f, function() { return module.exports._493(f,arguments.length) }),
      _494: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._494(f,arguments.length,x0) }),
      _495: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._495(f,arguments.length,x0) }),
      _496: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._496(f,arguments.length,x0) }),
      _497: x0 => x0.hasChildNodes(),
      _498: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._498(f,arguments.length,x0) }),
      _499: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._499(f,arguments.length,x0) }),
      _503: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._503(f,arguments.length,x0) }),
      _504: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._504(f,arguments.length,x0) }),
      _505: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._505(f,arguments.length,x0) }),
      _506: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._506(f,arguments.length,x0) }),
      _507: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._507(f,arguments.length,x0) }),
      _508: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._508(f,arguments.length,x0) }),
      _509: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._509(f,arguments.length,x0) }),
      _510: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._510(f,arguments.length,x0) }),
      _511: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._511(f,arguments.length,x0) }),
      _512: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._512(f,arguments.length,x0) }),
      _513: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._513(f,arguments.length,x0) }),
      _514: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._514(f,arguments.length,x0) }),
      _515: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._515(f,arguments.length,x0) }),
      _516: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._516(f,arguments.length,x0) }),
      _517: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._517(f,arguments.length,x0) }),
      _518: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._518(f,arguments.length,x0) }),
      _519: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._519(f,arguments.length,x0) }),
      _520: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._520(f,arguments.length,x0) }),
      _521: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._521(f,arguments.length,x0) }),
      _522: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._522(f,arguments.length,x0) }),
      _523: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._523(f,arguments.length,x0) }),
      _524: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._524(f,arguments.length,x0) }),
      _525: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._525(f,arguments.length,x0) }),
      _526: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._526(f,arguments.length,x0) }),
      _527: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._527(f,arguments.length,x0) }),
      _528: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._528(f,arguments.length,x0) }),
      _529: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._529(f,arguments.length,x0) }),
      _530: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._530(f,arguments.length,x0) }),
      _531: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._531(f,arguments.length,x0) }),
      _532: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._532(f,arguments.length,x0) }),
      _533: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._533(f,arguments.length,x0) }),
      _534: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._534(f,arguments.length,x0) }),
      _535: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._535(f,arguments.length,x0) }),
      _536: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._536(f,arguments.length,x0) }),
      _537: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._537(f,arguments.length,x0) }),
      _538: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._538(f,arguments.length,x0) }),
      _539: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._539(f,arguments.length,x0) }),
      _540: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._540(f,arguments.length,x0) }),
      _541: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._541(f,arguments.length,x0) }),
      _542: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._542(f,arguments.length,x0) }),
      _543: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._543(f,arguments.length,x0) }),
      _544: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._544(f,arguments.length,x0) }),
      _545: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._545(f,arguments.length,x0) }),
      _546: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._546(f,arguments.length,x0) }),
      _547: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._547(f,arguments.length,x0) }),
      _548: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._548(f,arguments.length,x0) }),
      _549: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._549(f,arguments.length,x0) }),
      _550: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._550(f,arguments.length,x0) }),
      _551: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._551(f,arguments.length,x0) }),
      _552: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._552(f,arguments.length,x0) }),
      _553: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._553(f,arguments.length,x0) }),
      _554: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._554(f,arguments.length,x0) }),
      _555: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._555(f,arguments.length,x0) }),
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
      _566: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._566(f,arguments.length,x0) }),
      _567: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._567(f,arguments.length,x0) }),
      _568: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._568(f,arguments.length,x0) }),
      _569: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._569(f,arguments.length,x0) }),
      _570: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._570(f,arguments.length,x0) }),
      _571: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._571(f,arguments.length,x0) }),
      _572: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._572(f,arguments.length,x0) }),
      _573: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
      _574: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._574(f,arguments.length,x0) }),
      _575: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._575(f,arguments.length,x0) }),
      _576: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._576(f,arguments.length,x0) }),
      _577: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._577(f,arguments.length,x0) }),
      _578: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._578(f,arguments.length,x0) }),
      _579: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._579(f,arguments.length,x0) }),
      _580: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._580(f,arguments.length,x0) }),
      _581: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._581(f,arguments.length,x0) }),
      _582: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._582(f,arguments.length,x0) }),
      _583: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._583(f,arguments.length,x0) }),
      _584: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._584(f,arguments.length,x0) }),
      _585: (x0,x1) => x0.item(x1),
      _586: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._586(f,arguments.length,x0) }),
      _587: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._587(f,arguments.length,x0) }),
      _588: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._588(f,arguments.length,x0) }),
      _589: x0 => x0.load(),
      _590: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._590(f,arguments.length,x0) }),
      _591: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._591(f,arguments.length,x0) }),
      _592: (x0,x1,x2) => x0.createElementNS(x1,x2),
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
      _608: (x0,x1,x2) => x0.scale(x1,x2),
      _609: (x0,x1) => x0.getComputedStyle(x1),
      _610: (x0,x1) => x0.getPropertyValue(x1),
      _611: x0 => x0.play(),
      _612: x0 => x0.pause(),
      _613: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._613(f,arguments.length,x0) }),
      _614: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._614(f,arguments.length,x0) }),
      _615: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._615(f,arguments.length,x0) }),
      _616: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._616(f,arguments.length,x0) }),
      _617: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._617(f,arguments.length,x0) }),
      _618: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._618(f,arguments.length,x0) }),
      _619: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._619(f,arguments.length,x0) }),
      _620: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._620(f,arguments.length,x0) }),
      _621: (x0,x1) => x0.namedItem(x1),
      _622: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._622(f,arguments.length,x0) }),
      _623: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._623(f,arguments.length,x0) }),
      _624: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._624(f,arguments.length,x0) }),
      _625: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._625(f,arguments.length,x0) }),
      _626: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._626(f,arguments.length,x0) }),
      _627: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._627(f,arguments.length,x0) }),
      _628: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._628(f,arguments.length,x0) }),
      _629: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._629(f,arguments.length,x0) }),
      _630: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._630(f,arguments.length,x0) }),
      _631: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._631(f,arguments.length,x0) }),
      _632: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._632(f,arguments.length,x0) }),
      _633: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._633(f,arguments.length,x0) }),
      _634: (x0,x1) => x0.removeProperty(x1),
      _635: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._635(f,arguments.length,x0) }),
      _636: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._636(f,arguments.length,x0) }),
      _637: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._637(f,arguments.length,x0) }),
      _638: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._638(f,arguments.length,x0) }),
      _639: x0 => x0.scrollIntoView(),
      _640: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._640(f,arguments.length,x0) }),
      _641: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._641(f,arguments.length,x0) }),
      _642: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._642(f,arguments.length,x0) }),
      _643: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._643(f,arguments.length,x0) }),
      _644: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._644(f,arguments.length,x0) }),
      _645: x0 => ({once: x0}),
      _646: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._646(f,arguments.length,x0) }),
      _647: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._647(f,arguments.length,x0) }),
      _648: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._648(f,arguments.length,x0) }),
      _649: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._649(f,arguments.length,x0) }),
      _650: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._650(f,arguments.length,x0) }),
      _651: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._651(f,arguments.length,x0) }),
      _652: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._652(f,arguments.length,x0) }),
      _653: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._653(f,arguments.length,x0) }),
      _654: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._654(f,arguments.length,x0) }),
      _655: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._655(f,arguments.length,x0) }),
      _656: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._656(f,arguments.length,x0) }),
      _657: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._657(f,arguments.length,x0) }),
      _658: x0 => new CustomEvent(x0),
      _659: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._659(f,arguments.length,x0) }),
      _660: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._660(f,arguments.length,x0) }),
      _661: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._661(f,arguments.length,x0) }),
      _662: () => new FormData(),
      _663: (x0,x1,x2) => x0.append(x1,x2),
      _664: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._664(f,arguments.length,x0) }),
      _665: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._665(f,arguments.length,x0) }),
      _666: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._666(f,arguments.length,x0) }),
      _671: o => o instanceof Array,
      _680: (a, b) => a == b ? 0 : (a > b ? 1 : -1),
      _681: a => a.length,
      _683: (a, i) => a[i],
      _684: (a, i, v) => a[i] = v,
      _686: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _689: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _690: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _691: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _692: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _693: o => o instanceof Uint8ClampedArray,
      _694: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _695: o => o instanceof Uint16Array,
      _696: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _697: o => o instanceof Int16Array,
      _698: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _699: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _700: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _701: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _702: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _705: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _706: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _707: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _708: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _709: (a, i) => a.push(i),
      _710: (t, s) => t.set(s),
      _712: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _714: o => o.buffer,
      _715: o => o.byteOffset,
      _716: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _717: (b, o) => new DataView(b, o),
      _718: (b, o, l) => new DataView(b, o, l),
      _719: Function.prototype.call.bind(DataView.prototype.getUint8),
      _720: Function.prototype.call.bind(DataView.prototype.setUint8),
      _721: Function.prototype.call.bind(DataView.prototype.getInt8),
      _722: Function.prototype.call.bind(DataView.prototype.setInt8),
      _723: Function.prototype.call.bind(DataView.prototype.getUint16),
      _724: Function.prototype.call.bind(DataView.prototype.setUint16),
      _725: Function.prototype.call.bind(DataView.prototype.getInt16),
      _726: Function.prototype.call.bind(DataView.prototype.setInt16),
      _727: Function.prototype.call.bind(DataView.prototype.getUint32),
      _728: Function.prototype.call.bind(DataView.prototype.setUint32),
      _729: Function.prototype.call.bind(DataView.prototype.getInt32),
      _730: Function.prototype.call.bind(DataView.prototype.setInt32),
      _735: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _736: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _737: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _738: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _739: Function.prototype.call.bind(Number.prototype.toString),
      _740: Function.prototype.call.bind(BigInt.prototype.toString),
      _741: Function.prototype.call.bind(Number.prototype.toString),
      _742: (d, digits) => d.toFixed(digits),
      _745: (d, precision) => d.toPrecision(precision),
      _780: (x0,x1) => { x0.onerror = x1 },
      _782: (x0,x1) => { x0.onload = x1 },
      _784: (x0,x1) => { x0.ontimeout = x1 },
      _794: (x0,x1) => { x0.timeout = x1 },
      _799: x0 => x0.status,
      _804: x0 => x0.responseText,
      _833: x0 => x0.length,
      _847: (x0,x1) => { x0.title = x1 },
      _868: (x0,x1) => { x0.innerText = x1 },
      _876: x0 => x0.offsetWidth,
      _877: x0 => x0.offsetHeight,
      _878: x0 => x0.style,
      _1019: (x0,x1) => { x0.onwheel = x1 },
      _1041: (x0,x1) => { x0.onpointerdown = x1 },
      _1043: (x0,x1) => { x0.onpointermove = x1 },
      _1075: x0 => x0.dataset,
      _1081: (x0,x1) => { x0.tabIndex = x1 },
      _1083: (x0,x1,x2) => { x0[x1] = x2 },
      _1131: x0 => x0.content,
      _1235: (x0,x1) => { x0.target = x1 },
      _1237: (x0,x1) => { x0.download = x1 },
      _1241: (x0,x1) => { x0.rel = x1 },
      _1262: (x0,x1) => { x0.href = x1 },
      _1293: (x0,x1) => { x0.src = x1 },
      _1308: (x0,x1) => { x0.alt = x1 },
      _1310: (x0,x1) => { x0.src = x1 },
      _1334: (x0,x1) => { x0.loading = x1 },
      _1355: (x0,x1) => { x0.src = x1 },
      _1362: (x0,x1) => { x0.allow = x1 },
      _1483: (x0,x1) => { x0.src = x1 },
      _1491: (x0,x1) => { x0.preload = x1 },
      _1495: x0 => x0.currentTime,
      _1496: (x0,x1) => { x0.currentTime = x1 },
      _1497: x0 => x0.duration,
      _1498: x0 => x0.paused,
      _1509: (x0,x1) => { x0.autoplay = x1 },
      _1513: (x0,x1) => { x0.controls = x1 },
      _1517: (x0,x1) => { x0.muted = x1 },
      _1787: x0 => x0.elements,
      _1791: (x0,x1) => { x0.htmlFor = x1 },
      _1807: (x0,x1) => { x0.autocomplete = x1 },
      _1810: x0 => x0.checked,
      _1811: (x0,x1) => { x0.checked = x1 },
      _1815: (x0,x1) => { x0.disabled = x1 },
      _1817: x0 => x0.files,
      _1835: (x0,x1) => { x0.max = x1 },
      _1837: (x0,x1) => { x0.maxLength = x1 },
      _1839: (x0,x1) => { x0.min = x1 },
      _1844: x0 => x0.name,
      _1845: (x0,x1) => { x0.name = x1 },
      _1849: (x0,x1) => { x0.placeholder = x1 },
      _1853: (x0,x1) => { x0.required = x1 },
      _1859: (x0,x1) => { x0.step = x1 },
      _1860: x0 => x0.type,
      _1861: (x0,x1) => { x0.type = x1 },
      _1864: x0 => x0.value,
      _1865: (x0,x1) => { x0.value = x1 },
      _1876: x0 => x0.selectionStart,
      _1899: (x0,x1) => { x0.disabled = x1 },
      _1914: (x0,x1) => { x0.type = x1 },
      _1948: x0 => x0.options,
      _1952: x0 => x0.selectedIndex,
      _1953: (x0,x1) => { x0.selectedIndex = x1 },
      _1954: x0 => x0.value,
      _1955: (x0,x1) => { x0.value = x1 },
      _1973: (x0,x1) => { x0.selected = x1 },
      _1974: x0 => x0.value,
      _1975: (x0,x1) => { x0.value = x1 },
      _1977: (x0,x1) => { x0.text = x1 },
      _1995: (x0,x1) => { x0.maxLength = x1 },
      _1998: x0 => x0.name,
      _1999: (x0,x1) => { x0.name = x1 },
      _2001: (x0,x1) => { x0.placeholder = x1 },
      _2005: (x0,x1) => { x0.required = x1 },
      _2007: (x0,x1) => { x0.rows = x1 },
      _2013: x0 => x0.value,
      _2014: (x0,x1) => { x0.value = x1 },
      _2100: x0 => x0.open,
      _2136: x0 => x0.content,
      _2156: x0 => x0.width,
      _2157: (x0,x1) => { x0.width = x1 },
      _2158: x0 => x0.height,
      _2159: (x0,x1) => { x0.height = x1 },
      _2196: (x0,x1) => { x0.globalAlpha = x1 },
      _2204: (x0,x1) => { x0.strokeStyle = x1 },
      _2206: (x0,x1) => { x0.fillStyle = x1 },
      _2218: (x0,x1) => { x0.lineWidth = x1 },
      _2220: (x0,x1) => { x0.lineCap = x1 },
      _2228: (x0,x1) => { x0.font = x1 },
      _2230: (x0,x1) => { x0.textAlign = x1 },
      _2232: (x0,x1) => { x0.textBaseline = x1 },
      _2248: x0 => x0.width,
      _2536: (x0,x1) => { x0.dropEffect = x1 },
      _2538: (x0,x1) => { x0.effectAllowed = x1 },
      _2553: x0 => x0.dataTransfer,
      _2557: () => globalThis.window,
      _2591: x0 => x0.document,
      _2594: x0 => x0.location,
      _2595: x0 => x0.history,
      _2620: x0 => x0.innerHeight,
      _2622: x0 => x0.scrollY,
      _2629: x0 => x0.devicePixelRatio,
      _2872: x0 => x0.performance,
      _2876: x0 => x0.sessionStorage,
      _2877: x0 => x0.localStorage,
      _2884: x0 => x0.href,
      _2885: (x0,x1) => { x0.href = x1 },
      _2891: x0 => x0.hostname,
      _2895: x0 => x0.pathname,
      _2897: x0 => x0.search,
      _2899: x0 => x0.hash,
      _3051: x0 => x0.data,
      _3098: (x0,x1) => { x0.onmessage = x1 },
      _3423: x0 => x0.readyState,
      _3432: x0 => x0.protocol,
      _3436: (x0,x1) => { x0.binaryType = x1 },
      _3439: x0 => x0.code,
      _3440: x0 => x0.reason,
      _5106: x0 => x0.type,
      _5107: x0 => x0.target,
      _5155: x0 => x0.length,
      _5157: x0 => x0.length,
      _5161: (x0,x1) => { x0.childList = x1 },
      _5167: (x0,x1) => { x0.subtree = x1 },
      _5192: x0 => x0.nodeType,
      _5195: x0 => x0.isConnected,
      _5197: x0 => x0.parentNode,
      _5198: x0 => x0.parentElement,
      _5199: x0 => x0.childNodes,
      _5200: x0 => x0.firstChild,
      _5201: x0 => x0.lastChild,
      _5203: x0 => x0.nextSibling,
      _5206: x0 => x0.textContent,
      _5207: (x0,x1) => { x0.textContent = x1 },
      _5211: () => globalThis.document,
      _5268: x0 => x0.documentElement,
      _5270: x0 => x0.scrollingElement,
      _5280: x0 => x0.referrer,
      _5284: x0 => x0.readyState,
      _5286: (x0,x1) => { x0.title = x1 },
      _5289: x0 => x0.body,
      _5291: x0 => x0.head,
      _5302: x0 => x0.hidden,
      _5332: x0 => x0.activeElement,
      _5613: x0 => x0.tagName,
      _5615: (x0,x1) => { x0.id = x1 },
      _5616: x0 => x0.className,
      _5617: (x0,x1) => { x0.className = x1 },
      _5618: x0 => x0.classList,
      _5624: x0 => x0.scrollTop,
      _5625: (x0,x1) => { x0.scrollTop = x1 },
      _5629: x0 => x0.scrollHeight,
      _5632: x0 => x0.clientWidth,
      _5633: x0 => x0.clientHeight,
      _5638: x0 => x0.innerHTML,
      _5639: (x0,x1) => { x0.innerHTML = x1 },
      _5642: x0 => x0.children,
      _5644: x0 => x0.lastElementChild,
      _5646: x0 => x0.previousElementSibling,
      _5944: x0 => x0.clientX,
      _5945: x0 => x0.clientY,
      _6011: x0 => x0.deltaY,
      _6043: x0 => x0.key,
      _6044: x0 => x0.code,
      _6119: x0 => x0.clientX,
      _6120: x0 => x0.clientY,
      _6130: x0 => x0.length,
      _6139: x0 => x0.touches,
      _6178: x0 => x0.pointerId,
      _6403: x0 => x0.style,
      _7154: x0 => x0.length,
      _7662: x0 => x0.ok,
      _9680: (x0,x1) => { x0.cssText = x1 },
      _9688: (x0,x1) => { x0.alignItems = x1 },
      _9734: (x0,x1) => { x0.backfaceVisibility = x1 },
      _9736: (x0,x1) => { x0.background = x1 },
      _9744: (x0,x1) => { x0.backgroundColor = x1 },
      _9746: (x0,x1) => { x0.backgroundImage = x1 },
      _9750: (x0,x1) => { x0.backgroundPosition = x1 },
      _9762: (x0,x1) => { x0.backgroundSize = x1 },
      _9790: (x0,x1) => { x0.border = x1 },
      _9820: (x0,x1) => { x0.borderBottom = x1 },
      _9906: (x0,x1) => { x0.borderRadius = x1 },
      _9942: (x0,x1) => { x0.bottom = x1 },
      _9946: (x0,x1) => { x0.boxShadow = x1 },
      _9958: (x0,x1) => { x0.boxSizing = x1 },
      _9986: (x0,x1) => { x0.color = x1 },
      _10058: (x0,x1) => { x0.cursor = x1 },
      _10067: x0 => x0.display,
      _10068: (x0,x1) => { x0.display = x1 },
      _10100: (x0,x1) => { x0.flex = x1 },
      _10104: (x0,x1) => { x0.flexDirection = x1 },
      _10108: (x0,x1) => { x0.flexGrow = x1 },
      _10112: (x0,x1) => { x0.flexWrap = x1 },
      _10132: (x0,x1) => { x0.fontFamily = x1 },
      _10144: (x0,x1) => { x0.fontSize = x1 },
      _10180: (x0,x1) => { x0.fontWeight = x1 },
      _10190: (x0,x1) => { x0.gap = x1 },
      _10226: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10231: x0 => x0.height,
      _10232: (x0,x1) => { x0.height = x1 },
      _10264: (x0,x1) => { x0.inset = x1 },
      _10282: (x0,x1) => { x0.justifyContent = x1 },
      _10288: (x0,x1) => { x0.left = x1 },
      _10290: (x0,x1) => { x0.letterSpacing = x1 },
      _10300: (x0,x1) => { x0.lineHeight = x1 },
      _10310: (x0,x1) => { x0.listStyle = x1 },
      _10318: (x0,x1) => { x0.margin = x1 },
      _10326: (x0,x1) => { x0.marginBottom = x1 },
      _10336: (x0,x1) => { x0.marginLeft = x1 },
      _10338: (x0,x1) => { x0.marginRight = x1 },
      _10340: (x0,x1) => { x0.marginTop = x1 },
      _10404: (x0,x1) => { x0.maxWidth = x1 },
      _10408: (x0,x1) => { x0.minHeight = x1 },
      _10414: (x0,x1) => { x0.minWidth = x1 },
      _10426: (x0,x1) => { x0.objectFit = x1 },
      _10444: (x0,x1) => { x0.opacity = x1 },
      _10450: (x0,x1) => { x0.outline = x1 },
      _10460: (x0,x1) => { x0.overflow = x1 },
      _10494: (x0,x1) => { x0.overflowY = x1 },
      _10508: (x0,x1) => { x0.padding = x1 },
      _10516: (x0,x1) => { x0.paddingBottom = x1 },
      _10528: (x0,x1) => { x0.paddingTop = x1 },
      _10546: (x0,x1) => { x0.perspective = x1 },
      _10548: (x0,x1) => { x0.perspectiveOrigin = x1 },
      _10556: (x0,x1) => { x0.pointerEvents = x1 },
      _10558: (x0,x1) => { x0.position = x1 },
      _10588: (x0,x1) => { x0.right = x1 },
      _10768: (x0,x1) => { x0.textAlign = x1 },
      _10784: (x0,x1) => { x0.textDecoration = x1 },
      _10850: (x0,x1) => { x0.top = x1 },
      _10854: (x0,x1) => { x0.transform = x1 },
      _10858: (x0,x1) => { x0.transformOrigin = x1 },
      _10860: (x0,x1) => { x0.transformStyle = x1 },
      _10862: (x0,x1) => { x0.transition = x1 },
      _10878: (x0,x1) => { x0.userSelect = x1 },
      _10914: (x0,x1) => { x0.whiteSpace = x1 },
      _10922: (x0,x1) => { x0.width = x1 },
      _10949: x0 => x0.zIndex,
      _10950: (x0,x1) => { x0.zIndex = x1 },
      _11290: x0 => x0.name,
      _11625: x0 => x0.top,
      _11628: x0 => x0.left,
      _11635: x0 => x0.width,
      _11637: x0 => x0.height,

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
