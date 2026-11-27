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
      _247: (x0,x1) => x0.createElement(x1),
      _248: (x0,x1) => x0.append(x1),
      _249: (x0,x1) => x0.querySelectorAll(x1),
      _250: (x0,x1) => x0.item(x1),
      _251: (x0,x1) => x0.getAttribute(x1),
      _252: (x0,x1,x2) => x0.toggle(x1,x2),
      _253: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _254: (x0,x1) => x0.closest(x1),
      _255: (x0,x1) => x0.querySelector(x1),
      _256: (x0,x1) => x0.item(x1),
      _257: x0 => x0.focus(),
      _258: (x0,x1) => x0.hasAttribute(x1),
      _259: (x0,x1,x2) => x0.prompt(x1,x2),
      _260: (x0,x1) => x0.item(x1),
      _261: (x0,x1) => ({method: x0,headers: x1}),
      _262: (x0,x1,x2) => x0.fetch(x1,x2),
      _263: x0 => x0.blob(),
      _264: x0 => globalThis.URL.createObjectURL(x0),
      _265: (x0,x1) => x0.appendChild(x1),
      _266: x0 => x0.click(),
      _267: x0 => x0.remove(),
      _268: x0 => globalThis.URL.revokeObjectURL(x0),
      _269: x0 => x0.preventDefault(),
      _270: (x0,x1) => x0.confirm(x1),
      _271: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._271(f,arguments.length,x0) }),
      _272: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _273: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._273(f,arguments.length,x0) }),
      _274: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._274(f,arguments.length,x0) }),
      _275: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._275(f,arguments.length,x0) }),
      _276: x0 => ({bubbles: x0}),
      _277: (x0,x1) => new Event(x0,x1),
      _278: (x0,x1) => x0.dispatchEvent(x1),
      _279: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._279(f,arguments.length,x0) }),
      _280: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._280(f,arguments.length,x0) }),
      _281: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._281(f,arguments.length,x0) }),
      _282: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._282(f,arguments.length,x0) }),
      _283: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._283(f,arguments.length,x0) }),
      _284: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _285: (x0,x1,x2) => x0.setData(x1,x2),
      _286: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._286(f,arguments.length,x0) }),
      _287: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._287(f,arguments.length,x0) }),
      _288: (x0,x1) => x0.getData(x1),
      _289: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._289(f,arguments.length,x0) }),
      _290: (x0,x1) => x0.add(x1),
      _291: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._291(f,arguments.length,x0) }),
      _292: x0 => x0.getBoundingClientRect(),
      _293: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._293(f,arguments.length,x0) }),
      _294: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _295: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._295(f,arguments.length,x0) }),
      _296: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._296(f,arguments.length,x0) }),
      _297: (x0,x1) => x0.remove(x1),
      _298: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._298(f,arguments.length,x0) }),
      _299: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._299(f,arguments.length,x0) }),
      _300: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._300(f,arguments.length,x0) }),
      _301: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._301(f,arguments.length,x0) }),
      _302: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._302(f,arguments.length,x0) }),
      _303: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._303(f,arguments.length,x0) }),
      _304: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._304(f,arguments.length,x0) }),
      _308: (x0,x1) => x0.item(x1),
      _309: (x0,x1) => x0.removeAttribute(x1),
      _310: (x0,x1) => x0.removeChild(x1),
      _311: x0 => new BroadcastChannel(x0),
      _312: (x0,x1) => x0.getElementById(x1),
      _313: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _314: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._314(f,arguments.length,x0) }),
      _315: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._315(f,arguments.length,x0) }),
      _316: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._316(f,arguments.length,x0) }),
      _317: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._317(f,arguments.length,x0) }),
      _318: (x0,x1) => x0.getItem(x1),
      _319: (x0,x1,x2) => x0.setItem(x1,x2),
      _320: (x0,x1) => x0.getContext(x1),
      _321: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._321(f,arguments.length,x0) }),
      _322: (x0,x1) => x0.requestAnimationFrame(x1),
      _323: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._323(f,arguments.length,x0) }),
      _324: (x0,x1) => x0.cancelAnimationFrame(x1),
      _325: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._325(f,arguments.length,x0) }),
      _326: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._326(f,arguments.length,x0) }),
      _327: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._327(f,arguments.length,x0) }),
      _328: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._328(f,arguments.length,x0) }),
      _329: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._329(f,arguments.length,x0) }),
      _330: (x0,x1) => x0.toggle(x1),
      _331: (x0,x1) => x0.contains(x1),
      _332: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _333: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _334: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _335: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _336: x0 => x0.save(),
      _337: x0 => x0.beginPath(),
      _338: (x0,x1,x2) => x0.moveTo(x1,x2),
      _339: (x0,x1,x2) => x0.lineTo(x1,x2),
      _340: x0 => x0.closePath(),
      _341: x0 => x0.clip(),
      _342: x0 => x0.restore(),
      _343: x0 => x0.stroke(),
      _344: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _345: (x0,x1) => x0.measureText(x1),
      _346: x0 => x0.fill(),
      _347: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _348: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _349: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _350: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _351: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _352: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._352(f,arguments.length,x0) }),
      _353: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._353(f,arguments.length,x0) }),
      _354: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._354(f,arguments.length,x0) }),
      _355: (x0,x1) => x0.createTextNode(x1),
      _356: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._356(f,arguments.length,x0) }),
      _357: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._357(f,arguments.length,x0) }),
      _358: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._358(f,arguments.length,x0) }),
      _359: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._359(f,arguments.length,x0) }),
      _360: x0 => x0.now(),
      _361: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _362: (x0,x1) => x0.querySelector(x1),
      _363: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._363(f,arguments.length,x0) }),
      _364: (x0,x1) => x0.contains(x1),
      _365: x0 => x0.reset(),
      _366: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._366(f,arguments.length,x0) }),
      _367: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _368: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._368(f,arguments.length,x0) }),
      _369: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._369(f,arguments.length,x0) }),
      _370: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._370(f,arguments.length,x0) }),
      _371: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._371(f,arguments.length,x0) }),
      _372: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._372(f,arguments.length,x0) }),
      _373: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._373(f,arguments.length,x0) }),
      _374: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._374(f,arguments.length,x0) }),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._378(f,arguments.length,x0) }),
      _379: (x0,x1) => x0.prompt(x1),
      _380: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._380(f,arguments.length,x0) }),
      _381: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._381(f,arguments.length,x0) }),
      _382: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._382(f,arguments.length,x0) }),
      _383: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._383(f,arguments.length,x0) }),
      _384: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._384(f,arguments.length,x0) }),
      _385: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._385(f,arguments.length,x0) }),
      _386: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._386(f,arguments.length,x0) }),
      _387: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._387(f,arguments.length,x0) }),
      _388: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._388(f,arguments.length,x0) }),
      _389: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._389(f,arguments.length,x0) }),
      _390: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._390(f,arguments.length,x0) }),
      _391: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._391(f,arguments.length,x0) }),
      _392: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._392(f,arguments.length,x0) }),
      _393: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._393(f,arguments.length,x0) }),
      _394: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._394(f,arguments.length,x0) }),
      _395: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._395(f,arguments.length,x0) }),
      _396: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._396(f,arguments.length,x0) }),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._398(f,arguments.length,x0) }),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: (x0,x1) => x0.postMessage(x1),
      _402: x0 => x0.close(),
      _403: (x0,x1) => x0.querySelectorAll(x1),
      _404: (x0,x1,x2) => x0.setProperty(x1,x2),
      _405: () => new XMLHttpRequest(),
      _408: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _409: (x0,x1) => x0.send(x1),
      _410: x0 => x0.send(),
      _412: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._412(f,arguments.length,x0) }),
      _413: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._413(f,arguments.length,x0) }),
      _414: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _415: (x0,x1,x2,x3) => x0.removeEventListener(x1,x2,x3),
      _417: x0 => x0.stopPropagation(),
      _420: (x0,x1) => new WebSocket(x0,x1),
      _421: (x0,x1) => x0.send(x1),
      _422: (x0,x1,x2) => x0.close(x1,x2),
      _424: x0 => x0.close(),
      _449: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._449(f,arguments.length,x0) }),
      _450: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._450(f,arguments.length,x0) }),
      _451: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._451(f,arguments.length,x0) }),
      _452: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._452(f,arguments.length,x0) }),
      _453: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._453(f,arguments.length,x0) }),
      _454: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._454(f,arguments.length,x0) }),
      _455: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._455(f,arguments.length,x0) }),
      _456: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._456(f,arguments.length,x0) }),
      _457: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._457(f,arguments.length,x0) }),
      _458: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._458(f,arguments.length,x0) }),
      _459: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._459(f,arguments.length,x0) }),
      _460: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._460(f,arguments.length,x0) }),
      _461: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._461(f,arguments.length,x0) }),
      _462: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._462(f,arguments.length,x0) }),
      _463: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._463(f,arguments.length,x0) }),
      _464: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._464(f,arguments.length,x0) }),
      _465: x0 => x0.disconnect(),
      _466: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._466(f,arguments.length,x0,x1) }),
      _467: x0 => new MutationObserver(x0),
      _468: () => ({}),
      _469: (x0,x1,x2) => x0.observe(x1,x2),
      _470: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._470(f,arguments.length,x0) }),
      _471: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._471(f,arguments.length,x0) }),
      _472: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._472(f,arguments.length,x0) }),
      _473: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._473(f,arguments.length,x0) }),
      _474: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._474(f,arguments.length,x0) }),
      _475: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._475(f,arguments.length,x0) }),
      _476: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._476(f,arguments.length,x0) }),
      _477: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._477(f,arguments.length,x0) }),
      _478: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._478(f,arguments.length,x0) }),
      _479: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._479(f,arguments.length,x0) }),
      _480: (x0,x1) => x0.item(x1),
      _481: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._481(f,arguments.length,x0) }),
      _482: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._482(f,arguments.length,x0) }),
      _483: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._483(f,arguments.length,x0) }),
      _484: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._484(f,arguments.length,x0) }),
      _485: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._485(f,arguments.length,x0) }),
      _486: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._486(f,arguments.length,x0) }),
      _487: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._487(f,arguments.length,x0) }),
      _488: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._488(f,arguments.length,x0) }),
      _489: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._489(f,arguments.length,x0) }),
      _490: x0 => x0.load(),
      _491: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._491(f,arguments.length,x0) }),
      _492: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._492(f,arguments.length,x0) }),
      _493: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._493(f,arguments.length,x0) }),
      _494: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._494(f,arguments.length,x0) }),
      _495: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._495(f,arguments.length,x0) }),
      _496: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._496(f,arguments.length,x0) }),
      _497: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._497(f,arguments.length,x0) }),
      _498: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._498(f,arguments.length,x0) }),
      _499: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._499(f,arguments.length,x0) }),
      _500: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._500(f,arguments.length,x0) }),
      _501: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._501(f,arguments.length,x0) }),
      _502: (x0,x1) => x0.setPointerCapture(x1),
      _503: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._503(f,arguments.length,x0) }),
      _504: (x0,x1) => x0.hasPointerCapture(x1),
      _505: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._505(f,arguments.length,x0) }),
      _506: (x0,x1) => x0.setLineDash(x1),
      _507: (x0,x1,x2) => x0.translate(x1,x2),
      _508: (x0,x1) => x0.rotate(x1),
      _509: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
      _510: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._510(f,arguments.length,x0) }),
      _511: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._511(f,arguments.length,x0) }),
      _512: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._512(f,arguments.length,x0) }),
      _513: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._513(f,arguments.length,x0) }),
      _514: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._514(f,arguments.length,x0) }),
      _515: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._515(f,arguments.length,x0) }),
      _516: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._516(f,arguments.length,x0) }),
      _517: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._517(f,arguments.length,x0) }),
      _518: (x0,x1,x2) => x0.scale(x1,x2),
      _519: (x0,x1) => x0.getComputedStyle(x1),
      _520: (x0,x1) => x0.getPropertyValue(x1),
      _521: x0 => x0.play(),
      _522: x0 => x0.pause(),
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
      _560: (module,f) => finalizeWrapper(f, function() { return module.exports._560(f,arguments.length) }),
      _561: (x0,x1,x2) => x0.setTimeout(x1,x2),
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
      _575: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._575(f,arguments.length,x0) }),
      _576: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._576(f,arguments.length,x0) }),
      _577: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._577(f,arguments.length,x0) }),
      _578: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._578(f,arguments.length,x0) }),
      _579: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._579(f,arguments.length,x0) }),
      _580: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._580(f,arguments.length,x0) }),
      _581: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._581(f,arguments.length,x0) }),
      _582: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._582(f,arguments.length,x0) }),
      _583: x0 => x0.hasChildNodes(),
      _584: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._584(f,arguments.length,x0) }),
      _585: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._585(f,arguments.length,x0) }),
      _586: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._586(f,arguments.length,x0) }),
      _587: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._587(f,arguments.length,x0) }),
      _588: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._588(f,arguments.length,x0) }),
      _589: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._589(f,arguments.length,x0) }),
      _590: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._590(f,arguments.length,x0) }),
      _591: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._591(f,arguments.length,x0) }),
      _592: (x0,x1) => x0.alert(x1),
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
      _615: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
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
      _629: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._629(f,arguments.length,x0) }),
      _630: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._630(f,arguments.length,x0) }),
      _631: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._631(f,arguments.length,x0) }),
      _632: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._632(f,arguments.length,x0) }),
      _633: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._633(f,arguments.length,x0) }),
      _634: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._634(f,arguments.length,x0) }),
      _635: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._635(f,arguments.length,x0) }),
      _636: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._636(f,arguments.length,x0) }),
      _637: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._637(f,arguments.length,x0) }),
      _638: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._638(f,arguments.length,x0) }),
      _639: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._639(f,arguments.length,x0) }),
      _640: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._640(f,arguments.length,x0) }),
      _641: (x0,x1) => x0.removeItem(x1),
      _642: (x0,x1,x2) => x0.open(x1,x2),
      _643: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._643(f,arguments.length,x0) }),
      _644: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._644(f,arguments.length,x0) }),
      _645: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._645(f,arguments.length,x0) }),
      _646: (x0,x1,x2) => x0.createElementNS(x1,x2),
      _647: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._647(f,arguments.length,x0) }),
      _648: x0 => x0.reload(),
      _649: x0 => x0.print(),
      _650: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._650(f,arguments.length,x0) }),
      _651: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._651(f,arguments.length,x0) }),
      _652: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._652(f,arguments.length,x0) }),
      _653: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._653(f,arguments.length,x0) }),
      _654: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._654(f,arguments.length,x0) }),
      _655: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._655(f,arguments.length,x0) }),
      _656: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._656(f,arguments.length,x0) }),
      _657: (x0,x1) => x0.namedItem(x1),
      _658: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._658(f,arguments.length,x0) }),
      _659: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._659(f,arguments.length,x0) }),
      _660: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._660(f,arguments.length,x0) }),
      _661: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._661(f,arguments.length,x0) }),
      _662: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._662(f,arguments.length,x0) }),
      _663: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._663(f,arguments.length,x0) }),
      _664: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._664(f,arguments.length,x0) }),
      _665: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._665(f,arguments.length,x0) }),
      _666: (x0,x1) => x0.removeProperty(x1),
      _667: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._667(f,arguments.length,x0) }),
      _668: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._668(f,arguments.length,x0) }),
      _669: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._669(f,arguments.length,x0) }),
      _670: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._670(f,arguments.length,x0) }),
      _671: x0 => x0.scrollIntoView(),
      _672: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._672(f,arguments.length,x0) }),
      _673: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._673(f,arguments.length,x0) }),
      _674: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._674(f,arguments.length,x0) }),
      _675: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._675(f,arguments.length,x0) }),
      _676: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._676(f,arguments.length,x0) }),
      _677: x0 => ({once: x0}),
      _678: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._678(f,arguments.length,x0) }),
      _679: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._679(f,arguments.length,x0) }),
      _680: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._680(f,arguments.length,x0) }),
      _681: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._681(f,arguments.length,x0) }),
      _682: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._682(f,arguments.length,x0) }),
      _683: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._683(f,arguments.length,x0) }),
      _684: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._684(f,arguments.length,x0) }),
      _685: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._685(f,arguments.length,x0) }),
      _686: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._686(f,arguments.length,x0) }),
      _687: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._687(f,arguments.length,x0) }),
      _688: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
      _690: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._690(f,arguments.length,x0) }),
      _691: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._691(f,arguments.length,x0) }),
      _692: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._692(f,arguments.length,x0) }),
      _693: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._693(f,arguments.length,x0) }),
      _701: x0 => new CustomEvent(x0),
      _706: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._706(f,arguments.length,x0) }),
      _707: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._707(f,arguments.length,x0) }),
      _708: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._708(f,arguments.length,x0) }),
      _709: () => new FormData(),
      _710: (x0,x1,x2) => x0.append(x1,x2),
      _711: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._711(f,arguments.length,x0) }),
      _712: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._712(f,arguments.length,x0) }),
      _713: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._713(f,arguments.length,x0) }),
      _717: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._717(f,arguments.length,x0) }),
      _718: o => o instanceof Array,
      _721: (a, l) => a.length = l,
      _723: (a, i) => a.splice(i, 1),
      _724: (a, s) => a.join(s),
      _727: (a, b) => a == b ? 0 : (a > b ? 1 : -1),
      _728: a => a.length,
      _729: (a, l) => a.length = l,
      _730: (a, i) => a[i],
      _731: (a, i, v) => a[i] = v,
      _733: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _736: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _737: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _738: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _739: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _740: o => o instanceof Uint8ClampedArray,
      _741: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _742: o => o instanceof Uint16Array,
      _743: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _744: o => o instanceof Int16Array,
      _745: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _746: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _747: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _748: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _749: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _752: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _753: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _754: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _755: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _756: (a, i) => a.push(i),
      _757: (t, s) => t.set(s),
      _759: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _761: o => o.buffer,
      _762: o => o.byteOffset,
      _763: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _764: (b, o) => new DataView(b, o),
      _765: (b, o, l) => new DataView(b, o, l),
      _766: Function.prototype.call.bind(DataView.prototype.getUint8),
      _767: Function.prototype.call.bind(DataView.prototype.setUint8),
      _768: Function.prototype.call.bind(DataView.prototype.getInt8),
      _769: Function.prototype.call.bind(DataView.prototype.setInt8),
      _770: Function.prototype.call.bind(DataView.prototype.getUint16),
      _771: Function.prototype.call.bind(DataView.prototype.setUint16),
      _772: Function.prototype.call.bind(DataView.prototype.getInt16),
      _773: Function.prototype.call.bind(DataView.prototype.setInt16),
      _774: Function.prototype.call.bind(DataView.prototype.getUint32),
      _775: Function.prototype.call.bind(DataView.prototype.setUint32),
      _776: Function.prototype.call.bind(DataView.prototype.getInt32),
      _777: Function.prototype.call.bind(DataView.prototype.setInt32),
      _782: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _783: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _784: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _785: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _786: Function.prototype.call.bind(Number.prototype.toString),
      _787: Function.prototype.call.bind(BigInt.prototype.toString),
      _788: Function.prototype.call.bind(Number.prototype.toString),
      _789: (d, digits) => d.toFixed(digits),
      _792: (d, precision) => d.toPrecision(precision),
      _824: (x0,x1) => { x0.onerror = x1 },
      _826: (x0,x1) => { x0.onload = x1 },
      _828: (x0,x1) => { x0.ontimeout = x1 },
      _838: (x0,x1) => { x0.timeout = x1 },
      _843: x0 => x0.status,
      _848: x0 => x0.responseText,
      _877: x0 => x0.length,
      _891: (x0,x1) => { x0.title = x1 },
      _912: (x0,x1) => { x0.innerText = x1 },
      _920: x0 => x0.offsetWidth,
      _921: x0 => x0.offsetHeight,
      _922: x0 => x0.style,
      _1063: (x0,x1) => { x0.onwheel = x1 },
      _1085: (x0,x1) => { x0.onpointerdown = x1 },
      _1087: (x0,x1) => { x0.onpointermove = x1 },
      _1119: x0 => x0.dataset,
      _1125: (x0,x1) => { x0.tabIndex = x1 },
      _1127: (x0,x1,x2) => { x0[x1] = x2 },
      _1175: x0 => x0.content,
      _1279: (x0,x1) => { x0.target = x1 },
      _1281: (x0,x1) => { x0.download = x1 },
      _1285: (x0,x1) => { x0.rel = x1 },
      _1306: (x0,x1) => { x0.href = x1 },
      _1337: (x0,x1) => { x0.src = x1 },
      _1351: (x0,x1) => { x0.alt = x1 },
      _1353: (x0,x1) => { x0.src = x1 },
      _1377: (x0,x1) => { x0.loading = x1 },
      _1398: (x0,x1) => { x0.src = x1 },
      _1405: (x0,x1) => { x0.allow = x1 },
      _1526: (x0,x1) => { x0.src = x1 },
      _1534: (x0,x1) => { x0.preload = x1 },
      _1538: x0 => x0.currentTime,
      _1539: (x0,x1) => { x0.currentTime = x1 },
      _1540: x0 => x0.duration,
      _1541: x0 => x0.paused,
      _1552: (x0,x1) => { x0.autoplay = x1 },
      _1556: (x0,x1) => { x0.controls = x1 },
      _1560: (x0,x1) => { x0.muted = x1 },
      _1830: x0 => x0.elements,
      _1834: (x0,x1) => { x0.htmlFor = x1 },
      _1850: (x0,x1) => { x0.autocomplete = x1 },
      _1853: x0 => x0.checked,
      _1854: (x0,x1) => { x0.checked = x1 },
      _1858: (x0,x1) => { x0.disabled = x1 },
      _1860: x0 => x0.files,
      _1878: (x0,x1) => { x0.max = x1 },
      _1880: (x0,x1) => { x0.maxLength = x1 },
      _1882: (x0,x1) => { x0.min = x1 },
      _1887: x0 => x0.name,
      _1888: (x0,x1) => { x0.name = x1 },
      _1892: (x0,x1) => { x0.placeholder = x1 },
      _1893: x0 => x0.readOnly,
      _1894: (x0,x1) => { x0.readOnly = x1 },
      _1896: (x0,x1) => { x0.required = x1 },
      _1902: (x0,x1) => { x0.step = x1 },
      _1903: x0 => x0.type,
      _1904: (x0,x1) => { x0.type = x1 },
      _1907: x0 => x0.value,
      _1908: (x0,x1) => { x0.value = x1 },
      _1919: x0 => x0.selectionStart,
      _1942: (x0,x1) => { x0.disabled = x1 },
      _1957: (x0,x1) => { x0.type = x1 },
      _1991: x0 => x0.options,
      _1995: x0 => x0.selectedIndex,
      _1996: (x0,x1) => { x0.selectedIndex = x1 },
      _1997: x0 => x0.value,
      _1998: (x0,x1) => { x0.value = x1 },
      _2016: (x0,x1) => { x0.selected = x1 },
      _2017: x0 => x0.value,
      _2018: (x0,x1) => { x0.value = x1 },
      _2020: (x0,x1) => { x0.text = x1 },
      _2038: (x0,x1) => { x0.maxLength = x1 },
      _2041: x0 => x0.name,
      _2042: (x0,x1) => { x0.name = x1 },
      _2044: (x0,x1) => { x0.placeholder = x1 },
      _2048: (x0,x1) => { x0.required = x1 },
      _2050: (x0,x1) => { x0.rows = x1 },
      _2056: x0 => x0.value,
      _2057: (x0,x1) => { x0.value = x1 },
      _2143: x0 => x0.open,
      _2179: x0 => x0.content,
      _2199: x0 => x0.width,
      _2200: (x0,x1) => { x0.width = x1 },
      _2201: x0 => x0.height,
      _2202: (x0,x1) => { x0.height = x1 },
      _2239: (x0,x1) => { x0.globalAlpha = x1 },
      _2247: (x0,x1) => { x0.strokeStyle = x1 },
      _2249: (x0,x1) => { x0.fillStyle = x1 },
      _2261: (x0,x1) => { x0.lineWidth = x1 },
      _2263: (x0,x1) => { x0.lineCap = x1 },
      _2271: (x0,x1) => { x0.font = x1 },
      _2273: (x0,x1) => { x0.textAlign = x1 },
      _2275: (x0,x1) => { x0.textBaseline = x1 },
      _2291: x0 => x0.width,
      _2579: (x0,x1) => { x0.dropEffect = x1 },
      _2581: (x0,x1) => { x0.effectAllowed = x1 },
      _2596: x0 => x0.dataTransfer,
      _2600: () => globalThis.window,
      _2637: x0 => x0.location,
      _2638: x0 => x0.history,
      _2662: x0 => x0.innerWidth,
      _2663: x0 => x0.innerHeight,
      _2665: x0 => x0.scrollY,
      _2672: x0 => x0.devicePixelRatio,
      _2915: x0 => x0.performance,
      _2919: x0 => x0.sessionStorage,
      _2920: x0 => x0.localStorage,
      _2928: (x0,x1) => { x0.href = x1 },
      _2934: x0 => x0.hostname,
      _2938: x0 => x0.pathname,
      _2940: x0 => x0.search,
      _2942: x0 => x0.hash,
      _3094: x0 => x0.data,
      _3141: (x0,x1) => { x0.onmessage = x1 },
      _3466: x0 => x0.readyState,
      _3475: x0 => x0.protocol,
      _3479: (x0,x1) => { x0.binaryType = x1 },
      _3482: x0 => x0.code,
      _3483: x0 => x0.reason,
      _5142: x0 => x0.type,
      _5143: x0 => x0.target,
      _5191: x0 => x0.length,
      _5193: x0 => x0.length,
      _5197: (x0,x1) => { x0.childList = x1 },
      _5203: (x0,x1) => { x0.subtree = x1 },
      _5228: x0 => x0.nodeType,
      _5231: x0 => x0.isConnected,
      _5233: x0 => x0.parentNode,
      _5234: x0 => x0.parentElement,
      _5235: x0 => x0.childNodes,
      _5236: x0 => x0.firstChild,
      _5237: x0 => x0.lastChild,
      _5239: x0 => x0.nextSibling,
      _5240: x0 => x0.nodeValue,
      _5242: x0 => x0.textContent,
      _5243: (x0,x1) => { x0.textContent = x1 },
      _5247: () => globalThis.document,
      _5304: x0 => x0.documentElement,
      _5320: x0 => x0.readyState,
      _5322: (x0,x1) => { x0.title = x1 },
      _5325: x0 => x0.body,
      _5338: x0 => x0.hidden,
      _5368: x0 => x0.activeElement,
      _5649: x0 => x0.tagName,
      _5651: (x0,x1) => { x0.id = x1 },
      _5652: x0 => x0.className,
      _5653: (x0,x1) => { x0.className = x1 },
      _5654: x0 => x0.classList,
      _5657: x0 => x0.attributes,
      _5660: x0 => x0.scrollTop,
      _5661: (x0,x1) => { x0.scrollTop = x1 },
      _5665: x0 => x0.scrollHeight,
      _5668: x0 => x0.clientWidth,
      _5669: x0 => x0.clientHeight,
      _5674: x0 => x0.innerHTML,
      _5675: (x0,x1) => { x0.innerHTML = x1 },
      _5678: x0 => x0.children,
      _5679: x0 => x0.firstElementChild,
      _5680: x0 => x0.lastElementChild,
      _5682: x0 => x0.previousElementSibling,
      _5683: x0 => x0.nextElementSibling,
      _5784: x0 => x0.length,
      _5788: x0 => x0.name,
      _5789: x0 => x0.value,
      _5802: x0 => x0.data,
      _5803: (x0,x1) => { x0.data = x1 },
      _5979: x0 => x0.clientX,
      _5980: x0 => x0.clientY,
      _6046: x0 => x0.deltaY,
      _6078: x0 => x0.key,
      _6079: x0 => x0.code,
      _6083: x0 => x0.altKey,
      _6154: x0 => x0.clientX,
      _6155: x0 => x0.clientY,
      _6165: x0 => x0.length,
      _6174: x0 => x0.touches,
      _6213: x0 => x0.pointerId,
      _6438: x0 => x0.style,
      _7189: x0 => x0.length,
      _7697: x0 => x0.ok,
      _9710: (x0,x1) => { x0.cssText = x1 },
      _9718: (x0,x1) => { x0.alignItems = x1 },
      _9766: (x0,x1) => { x0.background = x1 },
      _9774: (x0,x1) => { x0.backgroundColor = x1 },
      _9776: (x0,x1) => { x0.backgroundImage = x1 },
      _10016: (x0,x1) => { x0.color = x1 },
      _10088: (x0,x1) => { x0.cursor = x1 },
      _10097: x0 => x0.display,
      _10098: (x0,x1) => { x0.display = x1 },
      _10130: (x0,x1) => { x0.flex = x1 },
      _10134: (x0,x1) => { x0.flexDirection = x1 },
      _10162: (x0,x1) => { x0.fontFamily = x1 },
      _10174: (x0,x1) => { x0.fontSize = x1 },
      _10220: (x0,x1) => { x0.gap = x1 },
      _10256: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10261: x0 => x0.height,
      _10262: (x0,x1) => { x0.height = x1 },
      _10294: (x0,x1) => { x0.inset = x1 },
      _10312: (x0,x1) => { x0.justifyContent = x1 },
      _10318: (x0,x1) => { x0.left = x1 },
      _10330: (x0,x1) => { x0.lineHeight = x1 },
      _10370: (x0,x1) => { x0.marginTop = x1 },
      _10438: (x0,x1) => { x0.minHeight = x1 },
      _10456: (x0,x1) => { x0.objectFit = x1 },
      _10480: (x0,x1) => { x0.outline = x1 },
      _10490: (x0,x1) => { x0.overflow = x1 },
      _10524: (x0,x1) => { x0.overflowY = x1 },
      _10538: (x0,x1) => { x0.padding = x1 },
      _10546: (x0,x1) => { x0.paddingBottom = x1 },
      _10558: (x0,x1) => { x0.paddingTop = x1 },
      _10588: (x0,x1) => { x0.position = x1 },
      _10798: (x0,x1) => { x0.textAlign = x1 },
      _10880: (x0,x1) => { x0.top = x1 },
      _10884: (x0,x1) => { x0.transform = x1 },
      _10888: (x0,x1) => { x0.transformOrigin = x1 },
      _10892: (x0,x1) => { x0.transition = x1 },
      _10908: (x0,x1) => { x0.userSelect = x1 },
      _10944: (x0,x1) => { x0.whiteSpace = x1 },
      _10951: x0 => x0.width,
      _10952: (x0,x1) => { x0.width = x1 },
      _10979: x0 => x0.zIndex,
      _10980: (x0,x1) => { x0.zIndex = x1 },
      _11320: x0 => x0.name,
      _11655: x0 => x0.top,
      _11658: x0 => x0.left,
      _11665: x0 => x0.width,
      _11667: x0 => x0.height,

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
