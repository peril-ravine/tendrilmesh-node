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
      _51: (o) => {
        const typeofValue = typeof o;
        return (typeofValue === 'object') ||
            typeofValue === 'function';
      },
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
      _228: (jsArray, jsArrayOffset, wasmArray, wasmArrayOffset, length) => {
        const getValue = dartInstance.exports.$wasmF32ArrayGet;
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
      _244: (o, p) => o[p],
      _245: (o, p, v) => o[p] = v,
      _292: (x0,x1) => x0.createElement(x1),
      _293: (x0,x1) => x0.append(x1),
      _294: (x0,x1) => x0.getItem(x1),
      _295: (x0,x1,x2) => x0.setItem(x1,x2),
      _296: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._296(f,arguments.length,x0) }),
      _297: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _298: (x0,x1) => x0.getContext(x1),
      _299: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _300: x0 => x0.beginPath(),
      _301: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _302: x0 => x0.fill(),
      _303: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _304: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _305: x0 => x0.stroke(),
      _306: (x0,x1) => x0.querySelector(x1),
      _307: (x0,x1) => x0.createTextNode(x1),
      _308: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _309: (x0,x1,x2) => x0.moveTo(x1,x2),
      _310: (x0,x1,x2) => x0.lineTo(x1,x2),
      _311: x0 => x0.closePath(),
      _312: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _313: (x0,x1) => x0.item(x1),
      _314: (x0,x1,x2) => x0.toggle(x1,x2),
      _315: x0 => x0.preventDefault(),
      _316: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._316(f,arguments.length,x0) }),
      _317: x0 => x0.remove(),
      _318: x0 => x0.reset(),
      _319: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._319(f,arguments.length,x0) }),
      _320: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._320(f,arguments.length,x0) }),
      _321: (x0,x1) => x0.appendChild(x1),
      _322: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._322(f,arguments.length,x0) }),
      _323: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._323(f,arguments.length,x0) }),
      _324: x0 => x0.focus(),
      _325: (x0,x1) => x0.querySelectorAll(x1),
      _326: (x0,x1) => x0.item(x1),
      _327: (x0,x1) => x0.getAttribute(x1),
      _328: (x0,x1) => x0.contains(x1),
      _329: (x0,x1) => x0.querySelector(x1),
      _330: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._330(f,arguments.length,x0) }),
      _331: (x0,x1) => x0.getElementById(x1),
      _332: (x0,x1) => x0.querySelectorAll(x1),
      _333: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _334: (x0,x1,x2) => x0.setProperty(x1,x2),
      _335: (x0,x1) => x0.prompt(x1),
      _336: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._336(f,arguments.length,x0) }),
      _337: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._337(f,arguments.length,x0) }),
      _338: (x0,x1) => x0.add(x1),
      _339: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._339(f,arguments.length,x0) }),
      _340: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._340(f,arguments.length,x0) }),
      _341: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._341(f,arguments.length,x0) }),
      _342: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._342(f,arguments.length,x0) }),
      _343: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._343(f,arguments.length,x0) }),
      _344: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._344(f,arguments.length,x0) }),
      _345: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._345(f,arguments.length,x0) }),
      _346: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._346(f,arguments.length,x0) }),
      _347: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._347(f,arguments.length,x0) }),
      _348: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._348(f,arguments.length,x0) }),
      _349: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._349(f,arguments.length,x0) }),
      _350: (x0,x1) => x0.confirm(x1),
      _351: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._351(f,arguments.length,x0) }),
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
      _364: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._364(f,arguments.length,x0) }),
      _365: (x0,x1) => x0.closest(x1),
      _366: (x0,x1) => x0.hasAttribute(x1),
      _367: (x0,x1,x2) => x0.prompt(x1,x2),
      _368: (x0,x1) => x0.item(x1),
      _369: (x0,x1) => ({method: x0,headers: x1}),
      _370: (x0,x1,x2) => x0.fetch(x1,x2),
      _371: x0 => x0.blob(),
      _372: x0 => globalThis.URL.createObjectURL(x0),
      _373: x0 => x0.click(),
      _374: x0 => globalThis.URL.revokeObjectURL(x0),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._378(f,arguments.length,x0) }),
      _379: x0 => ({bubbles: x0}),
      _380: (x0,x1) => new Event(x0,x1),
      _381: (x0,x1) => x0.dispatchEvent(x1),
      _382: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._382(f,arguments.length,x0) }),
      _383: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._383(f,arguments.length,x0) }),
      _384: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._384(f,arguments.length,x0) }),
      _385: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._385(f,arguments.length,x0) }),
      _386: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._386(f,arguments.length,x0) }),
      _387: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _388: (x0,x1,x2) => x0.setData(x1,x2),
      _389: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._389(f,arguments.length,x0) }),
      _390: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._390(f,arguments.length,x0) }),
      _391: (x0,x1) => x0.getData(x1),
      _392: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._392(f,arguments.length,x0) }),
      _393: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._393(f,arguments.length,x0) }),
      _394: x0 => x0.getBoundingClientRect(),
      _395: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._395(f,arguments.length,x0) }),
      _396: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._396(f,arguments.length,x0) }),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (x0,x1) => x0.remove(x1),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._401(f,arguments.length,x0) }),
      _402: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._402(f,arguments.length,x0) }),
      _403: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._403(f,arguments.length,x0) }),
      _404: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._404(f,arguments.length,x0) }),
      _405: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._405(f,arguments.length,x0) }),
      _409: (x0,x1) => x0.item(x1),
      _410: (x0,x1) => x0.removeAttribute(x1),
      _411: (x0,x1) => x0.removeChild(x1),
      _412: x0 => new BroadcastChannel(x0),
      _413: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _414: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._414(f,arguments.length,x0) }),
      _415: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._415(f,arguments.length,x0) }),
      _416: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._416(f,arguments.length,x0) }),
      _417: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._417(f,arguments.length,x0) }),
      _418: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._418(f,arguments.length,x0) }),
      _419: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._419(f,arguments.length,x0) }),
      _420: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._420(f,arguments.length,x0) }),
      _421: (x0,x1) => x0.replaceWith(x1),
      _422: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._422(f,arguments.length,x0) }),
      _423: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._423(f,arguments.length,x0) }),
      _424: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._424(f,arguments.length,x0) }),
      _425: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._425(f,arguments.length,x0) }),
      _426: x0 => x0.hasChildNodes(),
      _427: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._427(f,arguments.length,x0) }),
      _428: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._428(f,arguments.length,x0) }),
      _429: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._429(f,arguments.length,x0) }),
      _430: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._430(f,arguments.length,x0) }),
      _431: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._431(f,arguments.length,x0) }),
      _432: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._432(f,arguments.length,x0) }),
      _433: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._433(f,arguments.length,x0) }),
      _434: (x0,x1) => x0.requestAnimationFrame(x1),
      _435: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._435(f,arguments.length,x0) }),
      _436: (x0,x1) => x0.cancelAnimationFrame(x1),
      _437: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._437(f,arguments.length,x0) }),
      _438: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._438(f,arguments.length,x0) }),
      _439: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._439(f,arguments.length,x0) }),
      _440: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._440(f,arguments.length,x0) }),
      _441: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._441(f,arguments.length,x0) }),
      _442: (x0,x1) => x0.toggle(x1),
      _443: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _444: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _445: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _446: x0 => x0.save(),
      _447: x0 => x0.clip(),
      _448: x0 => x0.restore(),
      _449: (x0,x1) => x0.measureText(x1),
      _450: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _451: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _452: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _453: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._453(f,arguments.length,x0) }),
      _454: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._454(f,arguments.length,x0) }),
      _455: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._455(f,arguments.length,x0) }),
      _456: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._456(f,arguments.length,x0) }),
      _457: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._457(f,arguments.length,x0) }),
      _458: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._458(f,arguments.length,x0) }),
      _459: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._459(f,arguments.length,x0) }),
      _460: (x0,x1) => x0.contains(x1),
      _461: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._461(f,arguments.length,x0) }),
      _462: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._462(f,arguments.length,x0) }),
      _463: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._463(f,arguments.length,x0) }),
      _464: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._464(f,arguments.length,x0) }),
      _465: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._465(f,arguments.length,x0) }),
      _466: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._466(f,arguments.length,x0) }),
      _467: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._467(f,arguments.length,x0) }),
      _468: x0 => x0.now(),
      _469: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _470: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._470(f,arguments.length,x0) }),
      _471: (x0,x1) => x0.postMessage(x1),
      _472: x0 => x0.close(),
      _473: () => new XMLHttpRequest(),
      _476: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _477: (x0,x1) => x0.send(x1),
      _478: x0 => x0.send(),
      _480: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._480(f,arguments.length,x0) }),
      _481: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._481(f,arguments.length,x0) }),
      _482: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _483: (x0,x1,x2,x3) => x0.removeEventListener(x1,x2,x3),
      _485: x0 => x0.stopPropagation(),
      _488: (x0,x1) => new WebSocket(x0,x1),
      _489: (x0,x1) => x0.send(x1),
      _490: (x0,x1,x2) => x0.close(x1,x2),
      _492: x0 => x0.close(),
      _493: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._493(f,arguments.length,x0) }),
      _494: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._494(f,arguments.length,x0) }),
      _495: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._495(f,arguments.length,x0) }),
      _496: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._496(f,arguments.length,x0) }),
      _497: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._497(f,arguments.length,x0) }),
      _498: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._498(f,arguments.length,x0) }),
      _499: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._499(f,arguments.length,x0) }),
      _500: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._500(f,arguments.length,x0) }),
      _501: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._501(f,arguments.length,x0) }),
      _502: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._502(f,arguments.length,x0) }),
      _503: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._503(f,arguments.length,x0) }),
      _504: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._504(f,arguments.length,x0) }),
      _505: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._505(f,arguments.length,x0) }),
      _506: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._506(f,arguments.length,x0) }),
      _507: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._507(f,arguments.length,x0) }),
      _508: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._508(f,arguments.length,x0) }),
      _509: x0 => x0.disconnect(),
      _510: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._510(f,arguments.length,x0,x1) }),
      _511: x0 => new MutationObserver(x0),
      _512: () => ({}),
      _513: (x0,x1,x2) => x0.observe(x1,x2),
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
      _524: (x0,x1) => x0.item(x1),
      _525: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._525(f,arguments.length,x0) }),
      _526: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._526(f,arguments.length,x0) }),
      _527: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._527(f,arguments.length,x0) }),
      _528: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._528(f,arguments.length,x0) }),
      _529: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._529(f,arguments.length,x0) }),
      _530: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._530(f,arguments.length,x0) }),
      _531: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._531(f,arguments.length,x0) }),
      _532: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._532(f,arguments.length,x0) }),
      _533: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._533(f,arguments.length,x0) }),
      _534: x0 => x0.load(),
      _535: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._535(f,arguments.length,x0) }),
      _536: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._536(f,arguments.length,x0) }),
      _537: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._537(f,arguments.length,x0) }),
      _538: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._538(f,arguments.length,x0) }),
      _539: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._539(f,arguments.length,x0) }),
      _540: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._540(f,arguments.length,x0) }),
      _541: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._541(f,arguments.length,x0) }),
      _542: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._542(f,arguments.length,x0) }),
      _543: (x0,x1,x2) => x0.scale(x1,x2),
      _544: (x0,x1) => x0.getComputedStyle(x1),
      _545: (x0,x1) => x0.getPropertyValue(x1),
      _546: x0 => x0.play(),
      _547: x0 => x0.pause(),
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
      _567: (module,f) => finalizeWrapper(f, function() { return module.exports._567(f,arguments.length) }),
      _568: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _569: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._569(f,arguments.length,x0) }),
      _570: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._570(f,arguments.length,x0) }),
      _571: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._571(f,arguments.length,x0) }),
      _572: (x0,x1) => x0.setPointerCapture(x1),
      _573: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._573(f,arguments.length,x0) }),
      _574: (x0,x1) => x0.hasPointerCapture(x1),
      _575: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._575(f,arguments.length,x0) }),
      _576: (x0,x1) => x0.setLineDash(x1),
      _577: (x0,x1,x2) => x0.translate(x1,x2),
      _578: (x0,x1) => x0.rotate(x1),
      _579: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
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
      _604: (x0,x1) => x0.error(x1),
      _605: (x0,x1) => x0.enable(x1),
      _606: (x0,x1,x2) => x0.blendFunc(x1,x2),
      _607: (x0,x1,x2) => x0.getUniformLocation(x1,x2),
      _608: x0 => x0.createBuffer(),
      _609: (x0,x1,x2) => x0.bindBuffer(x1,x2),
      _610: (x0,x1,x2,x3) => x0.bufferData(x1,x2,x3),
      _611: (x0,x1,x2,x3,x4) => x0.viewport(x1,x2,x3,x4),
      _612: (x0,x1,x2,x3,x4) => x0.clearColor(x1,x2,x3,x4),
      _613: (x0,x1) => x0.clear(x1),
      _614: x0 => x0.createTexture(),
      _615: (x0,x1,x2) => x0.bindTexture(x1,x2),
      _616: (x0,x1,x2,x3,x4,x5,x6) => x0.texImage2D(x1,x2,x3,x4,x5,x6),
      _617: (x0,x1,x2,x3) => x0.texParameteri(x1,x2,x3),
      _618: (x0,x1) => x0.useProgram(x1),
      _619: (x0,x1,x2,x3) => x0.uniformMatrix4fv(x1,x2,x3),
      _620: (x0,x1) => x0.activeTexture(x1),
      _621: (x0,x1,x2) => x0.uniform1i(x1,x2),
      _622: (x0,x1,x2,x3,x4,x5) => x0.uniform4f(x1,x2,x3,x4,x5),
      _623: (x0,x1) => x0.enableVertexAttribArray(x1),
      _624: (x0,x1,x2,x3,x4,x5,x6) => x0.vertexAttribPointer(x1,x2,x3,x4,x5,x6),
      _625: (x0,x1,x2,x3) => x0.drawArrays(x1,x2,x3),
      _626: x0 => x0.createProgram(),
      _627: (x0,x1,x2) => x0.attachShader(x1,x2),
      _628: (x0,x1) => x0.linkProgram(x1),
      _629: (x0,x1,x2) => x0.getProgramParameter(x1,x2),
      _630: (x0,x1) => x0.getProgramInfoLog(x1),
      _631: (x0,x1) => x0.createShader(x1),
      _632: (x0,x1,x2) => x0.shaderSource(x1,x2),
      _633: (x0,x1) => x0.compileShader(x1),
      _634: (x0,x1,x2) => x0.getShaderParameter(x1,x2),
      _635: (x0,x1) => x0.getShaderInfoLog(x1),
      _636: (x0,x1,x2,x3,x4,x5,x6,x7,x8,x9) => x0.texImage2D(x1,x2,x3,x4,x5,x6,x7,x8,x9),
      _637: (x0,x1,x2,x3) => x0.strokeText(x1,x2,x3),
      _638: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._638(f,arguments.length,x0) }),
      _639: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._639(f,arguments.length,x0) }),
      _640: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._640(f,arguments.length,x0) }),
      _641: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._641(f,arguments.length,x0) }),
      _642: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._642(f,arguments.length,x0) }),
      _643: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._643(f,arguments.length,x0) }),
      _644: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._644(f,arguments.length,x0) }),
      _645: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._645(f,arguments.length,x0) }),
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
      _658: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._658(f,arguments.length,x0) }),
      _659: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._659(f,arguments.length,x0) }),
      _660: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._660(f,arguments.length,x0) }),
      _661: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._661(f,arguments.length,x0) }),
      _662: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._662(f,arguments.length,x0) }),
      _663: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._663(f,arguments.length,x0) }),
      _664: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._664(f,arguments.length,x0) }),
      _665: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._665(f,arguments.length,x0) }),
      _666: (x0,x1) => x0.removeItem(x1),
      _667: (x0,x1,x2) => x0.open(x1,x2),
      _668: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._668(f,arguments.length,x0) }),
      _669: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._669(f,arguments.length,x0) }),
      _670: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._670(f,arguments.length,x0) }),
      _671: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._671(f,arguments.length,x0) }),
      _672: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._672(f,arguments.length,x0) }),
      _673: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._673(f,arguments.length,x0) }),
      _674: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._674(f,arguments.length,x0) }),
      _675: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._675(f,arguments.length,x0) }),
      _676: (x0,x1) => x0.alert(x1),
      _677: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._677(f,arguments.length,x0) }),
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
      _688: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._688(f,arguments.length,x0) }),
      _689: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._689(f,arguments.length,x0) }),
      _690: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._690(f,arguments.length,x0) }),
      _691: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._691(f,arguments.length,x0) }),
      _692: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._692(f,arguments.length,x0) }),
      _693: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._693(f,arguments.length,x0) }),
      _694: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._694(f,arguments.length,x0) }),
      _695: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._695(f,arguments.length,x0) }),
      _696: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._696(f,arguments.length,x0) }),
      _697: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._697(f,arguments.length,x0) }),
      _698: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._698(f,arguments.length,x0) }),
      _699: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._699(f,arguments.length,x0) }),
      _700: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._700(f,arguments.length,x0) }),
      _701: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._701(f,arguments.length,x0) }),
      _702: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._702(f,arguments.length,x0) }),
      _703: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._703(f,arguments.length,x0) }),
      _704: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._704(f,arguments.length,x0) }),
      _705: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._705(f,arguments.length,x0) }),
      _706: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._706(f,arguments.length,x0) }),
      _707: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._707(f,arguments.length,x0) }),
      _708: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._708(f,arguments.length,x0) }),
      _709: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._709(f,arguments.length,x0) }),
      _710: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._710(f,arguments.length,x0) }),
      _711: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._711(f,arguments.length,x0) }),
      _712: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._712(f,arguments.length,x0) }),
      _713: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._713(f,arguments.length,x0) }),
      _714: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._714(f,arguments.length,x0) }),
      _715: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._715(f,arguments.length,x0) }),
      _716: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._716(f,arguments.length,x0) }),
      _717: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._717(f,arguments.length,x0) }),
      _718: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._718(f,arguments.length,x0) }),
      _719: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._719(f,arguments.length,x0) }),
      _720: (x0,x1,x2) => x0.createElementNS(x1,x2),
      _721: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._721(f,arguments.length,x0) }),
      _722: x0 => x0.reload(),
      _723: x0 => x0.print(),
      _724: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._724(f,arguments.length,x0) }),
      _725: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._725(f,arguments.length,x0) }),
      _726: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._726(f,arguments.length,x0) }),
      _727: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._727(f,arguments.length,x0) }),
      _728: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._728(f,arguments.length,x0) }),
      _729: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._729(f,arguments.length,x0) }),
      _730: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._730(f,arguments.length,x0) }),
      _731: (x0,x1) => x0.namedItem(x1),
      _732: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._732(f,arguments.length,x0) }),
      _733: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._733(f,arguments.length,x0) }),
      _734: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._734(f,arguments.length,x0) }),
      _735: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._735(f,arguments.length,x0) }),
      _736: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._736(f,arguments.length,x0) }),
      _737: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._737(f,arguments.length,x0) }),
      _738: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._738(f,arguments.length,x0) }),
      _739: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._739(f,arguments.length,x0) }),
      _740: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._740(f,arguments.length,x0) }),
      _741: (x0,x1) => x0.removeProperty(x1),
      _742: x0 => x0.scrollIntoView(),
      _743: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._743(f,arguments.length,x0) }),
      _744: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._744(f,arguments.length,x0) }),
      _745: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._745(f,arguments.length,x0) }),
      _746: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._746(f,arguments.length,x0) }),
      _747: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._747(f,arguments.length,x0) }),
      _748: x0 => ({once: x0}),
      _749: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._749(f,arguments.length,x0) }),
      _750: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._750(f,arguments.length,x0) }),
      _751: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._751(f,arguments.length,x0) }),
      _752: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._752(f,arguments.length,x0) }),
      _753: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._753(f,arguments.length,x0) }),
      _754: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._754(f,arguments.length,x0) }),
      _755: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._755(f,arguments.length,x0) }),
      _756: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _757: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._757(f,arguments.length,x0) }),
      _758: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._758(f,arguments.length,x0) }),
      _759: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._759(f,arguments.length,x0) }),
      _760: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._760(f,arguments.length,x0) }),
      _761: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
      _763: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._763(f,arguments.length,x0) }),
      _764: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._764(f,arguments.length,x0) }),
      _765: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._765(f,arguments.length,x0) }),
      _766: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._766(f,arguments.length,x0) }),
      _767: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._767(f,arguments.length,x0) }),
      _775: x0 => new CustomEvent(x0),
      _776: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._776(f,arguments.length,x0) }),
      _777: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._777(f,arguments.length,x0) }),
      _778: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._778(f,arguments.length,x0) }),
      _779: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._779(f,arguments.length,x0) }),
      _780: (x0,x1) => x0.querySelectorAll(x1),
      _781: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._781(f,arguments.length,x0) }),
      _782: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._782(f,arguments.length,x0) }),
      _783: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._783(f,arguments.length,x0) }),
      _784: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._784(f,arguments.length,x0) }),
      _789: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._789(f,arguments.length,x0) }),
      _790: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._790(f,arguments.length,x0) }),
      _791: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._791(f,arguments.length,x0) }),
      _792: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._792(f,arguments.length,x0) }),
      _793: () => new FormData(),
      _794: (x0,x1,x2) => x0.append(x1,x2),
      _795: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._795(f,arguments.length,x0) }),
      _796: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._796(f,arguments.length,x0) }),
      _797: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._797(f,arguments.length,x0) }),
      _801: x0 => new Event(x0),
      _802: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._802(f,arguments.length,x0) }),
      _803: o => o instanceof Array,
      _806: (a, l) => a.length = l,
      _808: (a, i) => a.splice(i, 1),
      _809: (a, s) => a.join(s),
      _812: (a, b) => a == b ? 0 : (a > b ? 1 : -1),
      _813: a => a.length,
      _814: (a, l) => a.length = l,
      _815: (a, i) => a[i],
      _816: (a, i, v) => a[i] = v,
      _818: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _821: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _822: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _823: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _824: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _825: o => o instanceof Uint8ClampedArray,
      _826: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _827: o => o instanceof Uint16Array,
      _828: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _829: o => o instanceof Int16Array,
      _830: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _831: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _832: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _833: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _834: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _837: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _838: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _839: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _840: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _841: (a, i) => a.push(i),
      _842: (t, s) => t.set(s),
      _844: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _846: o => o.buffer,
      _847: o => o.byteOffset,
      _848: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _849: (b, o) => new DataView(b, o),
      _850: (b, o, l) => new DataView(b, o, l),
      _851: Function.prototype.call.bind(DataView.prototype.getUint8),
      _852: Function.prototype.call.bind(DataView.prototype.setUint8),
      _853: Function.prototype.call.bind(DataView.prototype.getInt8),
      _854: Function.prototype.call.bind(DataView.prototype.setInt8),
      _855: Function.prototype.call.bind(DataView.prototype.getUint16),
      _856: Function.prototype.call.bind(DataView.prototype.setUint16),
      _857: Function.prototype.call.bind(DataView.prototype.getInt16),
      _858: Function.prototype.call.bind(DataView.prototype.setInt16),
      _859: Function.prototype.call.bind(DataView.prototype.getUint32),
      _860: Function.prototype.call.bind(DataView.prototype.setUint32),
      _861: Function.prototype.call.bind(DataView.prototype.getInt32),
      _862: Function.prototype.call.bind(DataView.prototype.setInt32),
      _867: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _868: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _869: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _870: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _871: Function.prototype.call.bind(Number.prototype.toString),
      _872: Function.prototype.call.bind(BigInt.prototype.toString),
      _873: Function.prototype.call.bind(Number.prototype.toString),
      _874: (d, digits) => d.toFixed(digits),
      _877: (d, precision) => d.toPrecision(precision),
      _947: (x0,x1) => { x0.onerror = x1 },
      _949: (x0,x1) => { x0.onload = x1 },
      _951: (x0,x1) => { x0.ontimeout = x1 },
      _961: (x0,x1) => { x0.timeout = x1 },
      _966: x0 => x0.status,
      _971: x0 => x0.responseText,
      _1000: x0 => x0.length,
      _1014: (x0,x1) => { x0.title = x1 },
      _1022: (x0,x1) => { x0.hidden = x1 },
      _1035: (x0,x1) => { x0.innerText = x1 },
      _1043: x0 => x0.offsetWidth,
      _1044: x0 => x0.offsetHeight,
      _1045: x0 => x0.style,
      _1186: (x0,x1) => { x0.onwheel = x1 },
      _1208: (x0,x1) => { x0.onpointerdown = x1 },
      _1210: (x0,x1) => { x0.onpointermove = x1 },
      _1242: x0 => x0.dataset,
      _1248: (x0,x1) => { x0.tabIndex = x1 },
      _1250: (x0,x1,x2) => { x0[x1] = x2 },
      _1298: x0 => x0.content,
      _1402: (x0,x1) => { x0.target = x1 },
      _1404: (x0,x1) => { x0.download = x1 },
      _1408: (x0,x1) => { x0.rel = x1 },
      _1429: (x0,x1) => { x0.href = x1 },
      _1460: (x0,x1) => { x0.src = x1 },
      _1474: (x0,x1) => { x0.alt = x1 },
      _1476: (x0,x1) => { x0.src = x1 },
      _1500: (x0,x1) => { x0.loading = x1 },
      _1521: (x0,x1) => { x0.src = x1 },
      _1528: (x0,x1) => { x0.allow = x1 },
      _1649: (x0,x1) => { x0.src = x1 },
      _1657: (x0,x1) => { x0.preload = x1 },
      _1661: x0 => x0.currentTime,
      _1662: (x0,x1) => { x0.currentTime = x1 },
      _1663: x0 => x0.duration,
      _1664: x0 => x0.paused,
      _1675: (x0,x1) => { x0.autoplay = x1 },
      _1679: (x0,x1) => { x0.controls = x1 },
      _1683: (x0,x1) => { x0.muted = x1 },
      _1953: x0 => x0.elements,
      _1957: (x0,x1) => { x0.htmlFor = x1 },
      _1973: (x0,x1) => { x0.autocomplete = x1 },
      _1976: x0 => x0.checked,
      _1977: (x0,x1) => { x0.checked = x1 },
      _1981: (x0,x1) => { x0.disabled = x1 },
      _1983: x0 => x0.files,
      _2001: (x0,x1) => { x0.max = x1 },
      _2003: (x0,x1) => { x0.maxLength = x1 },
      _2005: (x0,x1) => { x0.min = x1 },
      _2010: x0 => x0.name,
      _2011: (x0,x1) => { x0.name = x1 },
      _2015: (x0,x1) => { x0.placeholder = x1 },
      _2016: x0 => x0.readOnly,
      _2017: (x0,x1) => { x0.readOnly = x1 },
      _2019: (x0,x1) => { x0.required = x1 },
      _2025: (x0,x1) => { x0.step = x1 },
      _2026: x0 => x0.type,
      _2027: (x0,x1) => { x0.type = x1 },
      _2030: x0 => x0.value,
      _2031: (x0,x1) => { x0.value = x1 },
      _2042: x0 => x0.selectionStart,
      _2065: (x0,x1) => { x0.disabled = x1 },
      _2080: (x0,x1) => { x0.type = x1 },
      _2114: x0 => x0.options,
      _2118: x0 => x0.selectedIndex,
      _2119: (x0,x1) => { x0.selectedIndex = x1 },
      _2120: x0 => x0.value,
      _2121: (x0,x1) => { x0.value = x1 },
      _2139: (x0,x1) => { x0.selected = x1 },
      _2140: x0 => x0.value,
      _2141: (x0,x1) => { x0.value = x1 },
      _2143: (x0,x1) => { x0.text = x1 },
      _2161: (x0,x1) => { x0.maxLength = x1 },
      _2164: x0 => x0.name,
      _2165: (x0,x1) => { x0.name = x1 },
      _2167: (x0,x1) => { x0.placeholder = x1 },
      _2171: (x0,x1) => { x0.required = x1 },
      _2173: (x0,x1) => { x0.rows = x1 },
      _2179: x0 => x0.value,
      _2180: (x0,x1) => { x0.value = x1 },
      _2266: x0 => x0.open,
      _2302: x0 => x0.content,
      _2322: x0 => x0.width,
      _2323: (x0,x1) => { x0.width = x1 },
      _2324: x0 => x0.height,
      _2325: (x0,x1) => { x0.height = x1 },
      _2362: (x0,x1) => { x0.globalAlpha = x1 },
      _2370: (x0,x1) => { x0.strokeStyle = x1 },
      _2372: (x0,x1) => { x0.fillStyle = x1 },
      _2384: (x0,x1) => { x0.lineWidth = x1 },
      _2386: (x0,x1) => { x0.lineCap = x1 },
      _2394: (x0,x1) => { x0.font = x1 },
      _2396: (x0,x1) => { x0.textAlign = x1 },
      _2398: (x0,x1) => { x0.textBaseline = x1 },
      _2414: x0 => x0.width,
      _2702: (x0,x1) => { x0.dropEffect = x1 },
      _2704: (x0,x1) => { x0.effectAllowed = x1 },
      _2719: x0 => x0.dataTransfer,
      _2723: () => globalThis.window,
      _2760: x0 => x0.location,
      _2761: x0 => x0.history,
      _2785: x0 => x0.innerWidth,
      _2786: x0 => x0.innerHeight,
      _2788: x0 => x0.scrollY,
      _2795: x0 => x0.devicePixelRatio,
      _3038: x0 => x0.performance,
      _3042: x0 => x0.sessionStorage,
      _3043: x0 => x0.localStorage,
      _3051: (x0,x1) => { x0.href = x1 },
      _3057: x0 => x0.hostname,
      _3061: x0 => x0.pathname,
      _3063: x0 => x0.search,
      _3065: x0 => x0.hash,
      _3217: x0 => x0.data,
      _3264: (x0,x1) => { x0.onmessage = x1 },
      _3589: x0 => x0.readyState,
      _3598: x0 => x0.protocol,
      _3602: (x0,x1) => { x0.binaryType = x1 },
      _3605: x0 => x0.code,
      _3606: x0 => x0.reason,
      _5238: x0 => x0.type,
      _5239: x0 => x0.target,
      _5287: x0 => x0.length,
      _5289: x0 => x0.length,
      _5293: (x0,x1) => { x0.childList = x1 },
      _5299: (x0,x1) => { x0.subtree = x1 },
      _5324: x0 => x0.nodeType,
      _5327: x0 => x0.isConnected,
      _5328: x0 => x0.ownerDocument,
      _5329: x0 => x0.parentNode,
      _5330: x0 => x0.parentElement,
      _5331: x0 => x0.childNodes,
      _5332: x0 => x0.firstChild,
      _5333: x0 => x0.lastChild,
      _5335: x0 => x0.nextSibling,
      _5336: x0 => x0.nodeValue,
      _5338: x0 => x0.textContent,
      _5339: (x0,x1) => { x0.textContent = x1 },
      _5343: () => globalThis.document,
      _5400: x0 => x0.documentElement,
      _5416: x0 => x0.readyState,
      _5418: (x0,x1) => { x0.title = x1 },
      _5421: x0 => x0.body,
      _5434: x0 => x0.hidden,
      _5464: x0 => x0.activeElement,
      _5743: x0 => x0.tagName,
      _5745: (x0,x1) => { x0.id = x1 },
      _5746: x0 => x0.className,
      _5747: (x0,x1) => { x0.className = x1 },
      _5748: x0 => x0.classList,
      _5751: x0 => x0.attributes,
      _5754: x0 => x0.scrollTop,
      _5755: (x0,x1) => { x0.scrollTop = x1 },
      _5759: x0 => x0.scrollHeight,
      _5762: x0 => x0.clientWidth,
      _5763: x0 => x0.clientHeight,
      _5768: x0 => x0.innerHTML,
      _5769: (x0,x1) => { x0.innerHTML = x1 },
      _5772: x0 => x0.children,
      _5773: x0 => x0.firstElementChild,
      _5774: x0 => x0.lastElementChild,
      _5775: x0 => x0.childElementCount,
      _5776: x0 => x0.previousElementSibling,
      _5777: x0 => x0.nextElementSibling,
      _5878: x0 => x0.length,
      _5882: x0 => x0.name,
      _5883: x0 => x0.value,
      _5896: x0 => x0.data,
      _5897: (x0,x1) => { x0.data = x1 },
      _6073: x0 => x0.clientX,
      _6074: x0 => x0.clientY,
      _6140: x0 => x0.deltaY,
      _6172: x0 => x0.key,
      _6173: x0 => x0.code,
      _6177: x0 => x0.altKey,
      _6248: x0 => x0.clientX,
      _6249: x0 => x0.clientY,
      _6259: x0 => x0.length,
      _6268: x0 => x0.touches,
      _6307: x0 => x0.pointerId,
      _6532: x0 => x0.style,
      _7283: x0 => x0.length,
      _7790: x0 => x0.ok,
      _9803: (x0,x1) => { x0.cssText = x1 },
      _9811: (x0,x1) => { x0.alignItems = x1 },
      _9859: (x0,x1) => { x0.background = x1 },
      _9867: (x0,x1) => { x0.backgroundColor = x1 },
      _9869: (x0,x1) => { x0.backgroundImage = x1 },
      _10109: (x0,x1) => { x0.color = x1 },
      _10181: (x0,x1) => { x0.cursor = x1 },
      _10190: x0 => x0.display,
      _10191: (x0,x1) => { x0.display = x1 },
      _10223: (x0,x1) => { x0.flex = x1 },
      _10227: (x0,x1) => { x0.flexDirection = x1 },
      _10255: (x0,x1) => { x0.fontFamily = x1 },
      _10267: (x0,x1) => { x0.fontSize = x1 },
      _10313: (x0,x1) => { x0.gap = x1 },
      _10349: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10354: x0 => x0.height,
      _10355: (x0,x1) => { x0.height = x1 },
      _10387: (x0,x1) => { x0.inset = x1 },
      _10405: (x0,x1) => { x0.justifyContent = x1 },
      _10411: (x0,x1) => { x0.left = x1 },
      _10423: (x0,x1) => { x0.lineHeight = x1 },
      _10441: (x0,x1) => { x0.margin = x1 },
      _10463: (x0,x1) => { x0.marginTop = x1 },
      _10531: (x0,x1) => { x0.minHeight = x1 },
      _10549: (x0,x1) => { x0.objectFit = x1 },
      _10573: (x0,x1) => { x0.outline = x1 },
      _10583: (x0,x1) => { x0.overflow = x1 },
      _10617: (x0,x1) => { x0.overflowY = x1 },
      _10631: (x0,x1) => { x0.padding = x1 },
      _10639: (x0,x1) => { x0.paddingBottom = x1 },
      _10651: (x0,x1) => { x0.paddingTop = x1 },
      _10681: (x0,x1) => { x0.position = x1 },
      _10891: (x0,x1) => { x0.textAlign = x1 },
      _10907: (x0,x1) => { x0.textDecoration = x1 },
      _10973: (x0,x1) => { x0.top = x1 },
      _10977: (x0,x1) => { x0.transform = x1 },
      _10981: (x0,x1) => { x0.transformOrigin = x1 },
      _10985: (x0,x1) => { x0.transition = x1 },
      _11001: (x0,x1) => { x0.userSelect = x1 },
      _11037: (x0,x1) => { x0.whiteSpace = x1 },
      _11044: x0 => x0.width,
      _11045: (x0,x1) => { x0.width = x1 },
      _11072: x0 => x0.zIndex,
      _11073: (x0,x1) => { x0.zIndex = x1 },
      _11413: x0 => x0.name,
      _11748: x0 => x0.top,
      _11751: x0 => x0.left,
      _11758: x0 => x0.width,
      _11760: x0 => x0.height,
      _12131: () => globalThis.console,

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
