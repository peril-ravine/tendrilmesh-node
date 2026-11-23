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
      _294: (x0,x1) => x0.getItem(x1),
      _295: (x0,x1,x2) => x0.setItem(x1,x2),
      _296: (x0,x1) => x0.append(x1),
      _297: (x0,x1) => x0.querySelectorAll(x1),
      _298: (x0,x1) => x0.item(x1),
      _299: (x0,x1) => x0.getAttribute(x1),
      _300: (x0,x1,x2) => x0.toggle(x1,x2),
      _301: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _302: (x0,x1) => x0.closest(x1),
      _303: (x0,x1) => x0.querySelector(x1),
      _304: (x0,x1) => x0.item(x1),
      _305: x0 => x0.focus(),
      _306: (x0,x1) => x0.hasAttribute(x1),
      _307: (x0,x1,x2) => x0.prompt(x1,x2),
      _308: (x0,x1) => x0.item(x1),
      _309: (x0,x1) => ({method: x0,headers: x1}),
      _310: (x0,x1,x2) => x0.fetch(x1,x2),
      _311: x0 => x0.blob(),
      _312: x0 => globalThis.URL.createObjectURL(x0),
      _313: (x0,x1) => x0.appendChild(x1),
      _314: x0 => x0.click(),
      _315: x0 => x0.remove(),
      _316: x0 => globalThis.URL.revokeObjectURL(x0),
      _317: (x0,x1) => x0.confirm(x1),
      _318: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._318(f,arguments.length,x0) }),
      _319: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _320: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._320(f,arguments.length,x0) }),
      _321: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._321(f,arguments.length,x0) }),
      _322: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._322(f,arguments.length,x0) }),
      _323: x0 => ({bubbles: x0}),
      _324: (x0,x1) => new Event(x0,x1),
      _325: (x0,x1) => x0.dispatchEvent(x1),
      _326: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._326(f,arguments.length,x0) }),
      _327: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._327(f,arguments.length,x0) }),
      _328: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._328(f,arguments.length,x0) }),
      _329: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._329(f,arguments.length,x0) }),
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
      _352: x0 => new BroadcastChannel(x0),
      _353: (x0,x1) => x0.getElementById(x1),
      _354: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _355: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._355(f,arguments.length,x0) }),
      _356: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._356(f,arguments.length,x0) }),
      _357: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._357(f,arguments.length,x0) }),
      _358: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._358(f,arguments.length,x0) }),
      _359: (x0,x1) => x0.getContext(x1),
      _360: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _361: x0 => x0.beginPath(),
      _362: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _363: x0 => x0.fill(),
      _364: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _365: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _366: x0 => x0.stroke(),
      _367: (x0,x1) => x0.createTextNode(x1),
      _368: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _369: (x0,x1,x2) => x0.moveTo(x1,x2),
      _370: (x0,x1,x2) => x0.lineTo(x1,x2),
      _371: x0 => x0.closePath(),
      _372: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._372(f,arguments.length,x0) }),
      _373: x0 => x0.reset(),
      _374: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._374(f,arguments.length,x0) }),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (x0,x1) => x0.contains(x1),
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
      _392: (x0,x1) => x0.removeItem(x1),
      _393: (x0,x1,x2) => x0.open(x1,x2),
      _394: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._394(f,arguments.length,x0) }),
      _395: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._395(f,arguments.length,x0) }),
      _396: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._396(f,arguments.length,x0) }),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._398(f,arguments.length,x0) }),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._401(f,arguments.length,x0) }),
      _402: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._402(f,arguments.length,x0) }),
      _403: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._403(f,arguments.length,x0) }),
      _404: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._404(f,arguments.length,x0) }),
      _405: (x0,x1) => x0.removeChild(x1),
      _406: (x0,x1) => x0.postMessage(x1),
      _407: x0 => x0.close(),
      _408: (x0,x1) => x0.querySelectorAll(x1),
      _409: (x0,x1,x2) => x0.setProperty(x1,x2),
      _410: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._410(f,arguments.length,x0) }),
      _411: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._411(f,arguments.length,x0) }),
      _412: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._412(f,arguments.length,x0) }),
      _413: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._413(f,arguments.length,x0) }),
      _414: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._414(f,arguments.length,x0) }),
      _415: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._415(f,arguments.length,x0) }),
      _416: (x0,x1) => x0.removeAttribute(x1),
      _417: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._417(f,arguments.length,x0) }),
      _418: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._418(f,arguments.length,x0) }),
      _419: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._419(f,arguments.length,x0) }),
      _420: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._420(f,arguments.length,x0) }),
      _421: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._421(f,arguments.length,x0) }),
      _422: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._422(f,arguments.length,x0) }),
      _423: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._423(f,arguments.length,x0) }),
      _424: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._424(f,arguments.length,x0) }),
      _425: x0 => x0.disconnect(),
      _426: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._426(f,arguments.length,x0,x1) }),
      _427: x0 => new MutationObserver(x0),
      _428: () => ({}),
      _429: (x0,x1,x2) => x0.observe(x1,x2),
      _430: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._430(f,arguments.length,x0) }),
      _431: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._431(f,arguments.length,x0) }),
      _432: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._432(f,arguments.length,x0) }),
      _433: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._433(f,arguments.length,x0) }),
      _434: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._434(f,arguments.length,x0) }),
      _435: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._435(f,arguments.length,x0) }),
      _436: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._436(f,arguments.length,x0) }),
      _437: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _438: x0 => x0.now(),
      _439: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _440: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _441: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _442: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _443: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _444: (x0,x1) => x0.measureText(x1),
      _445: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _446: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._446(f,arguments.length,x0) }),
      _447: (x0,x1) => x0.requestAnimationFrame(x1),
      _448: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._448(f,arguments.length,x0) }),
      _449: (x0,x1) => x0.cancelAnimationFrame(x1),
      _450: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._450(f,arguments.length,x0) }),
      _451: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._451(f,arguments.length,x0) }),
      _452: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._452(f,arguments.length,x0) }),
      _453: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._453(f,arguments.length,x0) }),
      _454: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._454(f,arguments.length,x0) }),
      _455: (x0,x1) => x0.toggle(x1),
      _456: x0 => x0.save(),
      _457: x0 => x0.clip(),
      _458: x0 => x0.restore(),
      _459: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _460: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._460(f,arguments.length,x0) }),
      _461: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._461(f,arguments.length,x0) }),
      _462: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._462(f,arguments.length,x0) }),
      _463: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._463(f,arguments.length,x0) }),
      _464: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._464(f,arguments.length,x0) }),
      _465: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._465(f,arguments.length,x0) }),
      _466: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._466(f,arguments.length,x0) }),
      _467: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._467(f,arguments.length,x0) }),
      _468: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._468(f,arguments.length,x0) }),
      _469: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._469(f,arguments.length,x0) }),
      _470: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._470(f,arguments.length,x0) }),
      _471: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._471(f,arguments.length,x0) }),
      _472: (x0,x1) => x0.contains(x1),
      _473: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._473(f,arguments.length,x0) }),
      _474: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._474(f,arguments.length,x0) }),
      _475: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._475(f,arguments.length,x0) }),
      _476: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._476(f,arguments.length,x0) }),
      _477: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._477(f,arguments.length,x0) }),
      _478: (x0,x1) => x0.setPointerCapture(x1),
      _479: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._479(f,arguments.length,x0) }),
      _480: (x0,x1) => x0.hasPointerCapture(x1),
      _481: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._481(f,arguments.length,x0) }),
      _482: (x0,x1) => x0.setLineDash(x1),
      _483: (x0,x1,x2) => x0.translate(x1,x2),
      _484: (x0,x1) => x0.rotate(x1),
      _485: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
      _486: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._486(f,arguments.length,x0) }),
      _487: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._487(f,arguments.length,x0) }),
      _488: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._488(f,arguments.length,x0) }),
      _489: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._489(f,arguments.length,x0) }),
      _490: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._490(f,arguments.length,x0) }),
      _491: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._491(f,arguments.length,x0) }),
      _492: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._492(f,arguments.length,x0) }),
      _493: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._493(f,arguments.length,x0) }),
      _494: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._494(f,arguments.length,x0) }),
      _495: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._495(f,arguments.length,x0) }),
      _496: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._496(f,arguments.length,x0) }),
      _497: (x0,x1) => x0.alert(x1),
      _498: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._498(f,arguments.length,x0) }),
      _499: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _500: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._500(f,arguments.length,x0) }),
      _501: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._501(f,arguments.length,x0) }),
      _502: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._502(f,arguments.length,x0) }),
      _503: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._503(f,arguments.length,x0) }),
      _504: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._504(f,arguments.length,x0) }),
      _505: (module,f) => finalizeWrapper(f, function() { return module.exports._505(f,arguments.length) }),
      _506: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _507: (module,f) => finalizeWrapper(f, function() { return module.exports._507(f,arguments.length) }),
      _508: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._508(f,arguments.length,x0) }),
      _509: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._509(f,arguments.length,x0) }),
      _510: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._510(f,arguments.length,x0) }),
      _511: x0 => x0.hasChildNodes(),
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
      _583: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._583(f,arguments.length,x0) }),
      _584: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._584(f,arguments.length,x0) }),
      _585: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._585(f,arguments.length,x0) }),
      _586: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._586(f,arguments.length,x0) }),
      _587: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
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
      _599: (x0,x1) => x0.item(x1),
      _600: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._600(f,arguments.length,x0) }),
      _601: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._601(f,arguments.length,x0) }),
      _602: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._602(f,arguments.length,x0) }),
      _603: x0 => x0.load(),
      _604: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._604(f,arguments.length,x0) }),
      _605: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._605(f,arguments.length,x0) }),
      _606: (x0,x1,x2) => x0.createElementNS(x1,x2),
      _607: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._607(f,arguments.length,x0) }),
      _608: x0 => x0.reload(),
      _609: x0 => x0.print(),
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
      _624: (x0,x1,x2) => x0.scale(x1,x2),
      _625: (x0,x1) => x0.getComputedStyle(x1),
      _626: (x0,x1) => x0.getPropertyValue(x1),
      _627: x0 => x0.play(),
      _628: x0 => x0.pause(),
      _629: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._629(f,arguments.length,x0) }),
      _630: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._630(f,arguments.length,x0) }),
      _631: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._631(f,arguments.length,x0) }),
      _632: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._632(f,arguments.length,x0) }),
      _633: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._633(f,arguments.length,x0) }),
      _634: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._634(f,arguments.length,x0) }),
      _635: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._635(f,arguments.length,x0) }),
      _636: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._636(f,arguments.length,x0) }),
      _637: (x0,x1) => x0.namedItem(x1),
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
      _650: (x0,x1) => x0.removeProperty(x1),
      _651: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._651(f,arguments.length,x0) }),
      _652: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._652(f,arguments.length,x0) }),
      _653: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._653(f,arguments.length,x0) }),
      _654: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._654(f,arguments.length,x0) }),
      _655: x0 => x0.scrollIntoView(),
      _656: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._656(f,arguments.length,x0) }),
      _657: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._657(f,arguments.length,x0) }),
      _658: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._658(f,arguments.length,x0) }),
      _659: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._659(f,arguments.length,x0) }),
      _660: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._660(f,arguments.length,x0) }),
      _661: x0 => ({once: x0}),
      _662: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._662(f,arguments.length,x0) }),
      _663: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._663(f,arguments.length,x0) }),
      _664: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._664(f,arguments.length,x0) }),
      _665: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._665(f,arguments.length,x0) }),
      _666: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._666(f,arguments.length,x0) }),
      _667: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._667(f,arguments.length,x0) }),
      _668: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._668(f,arguments.length,x0) }),
      _669: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._669(f,arguments.length,x0) }),
      _670: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._670(f,arguments.length,x0) }),
      _671: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._671(f,arguments.length,x0) }),
      _672: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._672(f,arguments.length,x0) }),
      _673: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._673(f,arguments.length,x0) }),
      _674: x0 => new CustomEvent(x0),
      _675: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._675(f,arguments.length,x0) }),
      _676: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._676(f,arguments.length,x0) }),
      _677: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._677(f,arguments.length,x0) }),
      _678: () => new FormData(),
      _679: (x0,x1,x2) => x0.append(x1,x2),
      _680: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._680(f,arguments.length,x0) }),
      _681: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._681(f,arguments.length,x0) }),
      _682: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._682(f,arguments.length,x0) }),
      _686: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._686(f,arguments.length,x0) }),
      _687: o => o instanceof Array,
      _696: (a, b) => a == b ? 0 : (a > b ? 1 : -1),
      _697: a => a.length,
      _699: (a, i) => a[i],
      _700: (a, i, v) => a[i] = v,
      _702: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _705: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _706: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _707: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _708: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _709: o => o instanceof Uint8ClampedArray,
      _710: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _711: o => o instanceof Uint16Array,
      _712: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _713: o => o instanceof Int16Array,
      _714: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _715: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _716: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _717: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _718: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _721: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _722: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _723: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _724: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _725: (a, i) => a.push(i),
      _726: (t, s) => t.set(s),
      _728: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _730: o => o.buffer,
      _731: o => o.byteOffset,
      _732: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _733: (b, o) => new DataView(b, o),
      _734: (b, o, l) => new DataView(b, o, l),
      _735: Function.prototype.call.bind(DataView.prototype.getUint8),
      _736: Function.prototype.call.bind(DataView.prototype.setUint8),
      _737: Function.prototype.call.bind(DataView.prototype.getInt8),
      _738: Function.prototype.call.bind(DataView.prototype.setInt8),
      _739: Function.prototype.call.bind(DataView.prototype.getUint16),
      _740: Function.prototype.call.bind(DataView.prototype.setUint16),
      _741: Function.prototype.call.bind(DataView.prototype.getInt16),
      _742: Function.prototype.call.bind(DataView.prototype.setInt16),
      _743: Function.prototype.call.bind(DataView.prototype.getUint32),
      _744: Function.prototype.call.bind(DataView.prototype.setUint32),
      _745: Function.prototype.call.bind(DataView.prototype.getInt32),
      _746: Function.prototype.call.bind(DataView.prototype.setInt32),
      _751: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _752: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _753: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _754: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _755: Function.prototype.call.bind(Number.prototype.toString),
      _756: Function.prototype.call.bind(BigInt.prototype.toString),
      _757: Function.prototype.call.bind(Number.prototype.toString),
      _758: (d, digits) => d.toFixed(digits),
      _761: (d, precision) => d.toPrecision(precision),
      _796: (x0,x1) => { x0.onerror = x1 },
      _798: (x0,x1) => { x0.onload = x1 },
      _800: (x0,x1) => { x0.ontimeout = x1 },
      _810: (x0,x1) => { x0.timeout = x1 },
      _815: x0 => x0.status,
      _820: x0 => x0.responseText,
      _849: x0 => x0.length,
      _863: (x0,x1) => { x0.title = x1 },
      _884: (x0,x1) => { x0.innerText = x1 },
      _892: x0 => x0.offsetWidth,
      _893: x0 => x0.offsetHeight,
      _894: x0 => x0.style,
      _1035: (x0,x1) => { x0.onwheel = x1 },
      _1057: (x0,x1) => { x0.onpointerdown = x1 },
      _1059: (x0,x1) => { x0.onpointermove = x1 },
      _1091: x0 => x0.dataset,
      _1097: (x0,x1) => { x0.tabIndex = x1 },
      _1099: (x0,x1,x2) => { x0[x1] = x2 },
      _1147: x0 => x0.content,
      _1251: (x0,x1) => { x0.target = x1 },
      _1253: (x0,x1) => { x0.download = x1 },
      _1257: (x0,x1) => { x0.rel = x1 },
      _1278: (x0,x1) => { x0.href = x1 },
      _1309: (x0,x1) => { x0.src = x1 },
      _1324: (x0,x1) => { x0.alt = x1 },
      _1326: (x0,x1) => { x0.src = x1 },
      _1350: (x0,x1) => { x0.loading = x1 },
      _1371: (x0,x1) => { x0.src = x1 },
      _1378: (x0,x1) => { x0.allow = x1 },
      _1499: (x0,x1) => { x0.src = x1 },
      _1507: (x0,x1) => { x0.preload = x1 },
      _1511: x0 => x0.currentTime,
      _1512: (x0,x1) => { x0.currentTime = x1 },
      _1513: x0 => x0.duration,
      _1514: x0 => x0.paused,
      _1525: (x0,x1) => { x0.autoplay = x1 },
      _1529: (x0,x1) => { x0.controls = x1 },
      _1533: (x0,x1) => { x0.muted = x1 },
      _1803: x0 => x0.elements,
      _1807: (x0,x1) => { x0.htmlFor = x1 },
      _1823: (x0,x1) => { x0.autocomplete = x1 },
      _1826: x0 => x0.checked,
      _1827: (x0,x1) => { x0.checked = x1 },
      _1831: (x0,x1) => { x0.disabled = x1 },
      _1833: x0 => x0.files,
      _1851: (x0,x1) => { x0.max = x1 },
      _1853: (x0,x1) => { x0.maxLength = x1 },
      _1855: (x0,x1) => { x0.min = x1 },
      _1860: x0 => x0.name,
      _1861: (x0,x1) => { x0.name = x1 },
      _1865: (x0,x1) => { x0.placeholder = x1 },
      _1869: (x0,x1) => { x0.required = x1 },
      _1875: (x0,x1) => { x0.step = x1 },
      _1876: x0 => x0.type,
      _1877: (x0,x1) => { x0.type = x1 },
      _1880: x0 => x0.value,
      _1881: (x0,x1) => { x0.value = x1 },
      _1892: x0 => x0.selectionStart,
      _1915: (x0,x1) => { x0.disabled = x1 },
      _1930: (x0,x1) => { x0.type = x1 },
      _1964: x0 => x0.options,
      _1968: x0 => x0.selectedIndex,
      _1969: (x0,x1) => { x0.selectedIndex = x1 },
      _1970: x0 => x0.value,
      _1971: (x0,x1) => { x0.value = x1 },
      _1989: (x0,x1) => { x0.selected = x1 },
      _1990: x0 => x0.value,
      _1991: (x0,x1) => { x0.value = x1 },
      _1993: (x0,x1) => { x0.text = x1 },
      _2011: (x0,x1) => { x0.maxLength = x1 },
      _2014: x0 => x0.name,
      _2015: (x0,x1) => { x0.name = x1 },
      _2017: (x0,x1) => { x0.placeholder = x1 },
      _2021: (x0,x1) => { x0.required = x1 },
      _2023: (x0,x1) => { x0.rows = x1 },
      _2029: x0 => x0.value,
      _2030: (x0,x1) => { x0.value = x1 },
      _2116: x0 => x0.open,
      _2152: x0 => x0.content,
      _2172: x0 => x0.width,
      _2173: (x0,x1) => { x0.width = x1 },
      _2174: x0 => x0.height,
      _2175: (x0,x1) => { x0.height = x1 },
      _2212: (x0,x1) => { x0.globalAlpha = x1 },
      _2220: (x0,x1) => { x0.strokeStyle = x1 },
      _2222: (x0,x1) => { x0.fillStyle = x1 },
      _2234: (x0,x1) => { x0.lineWidth = x1 },
      _2236: (x0,x1) => { x0.lineCap = x1 },
      _2244: (x0,x1) => { x0.font = x1 },
      _2246: (x0,x1) => { x0.textAlign = x1 },
      _2248: (x0,x1) => { x0.textBaseline = x1 },
      _2264: x0 => x0.width,
      _2552: (x0,x1) => { x0.dropEffect = x1 },
      _2554: (x0,x1) => { x0.effectAllowed = x1 },
      _2569: x0 => x0.dataTransfer,
      _2573: () => globalThis.window,
      _2610: x0 => x0.location,
      _2611: x0 => x0.history,
      _2635: x0 => x0.innerWidth,
      _2636: x0 => x0.innerHeight,
      _2638: x0 => x0.scrollY,
      _2645: x0 => x0.devicePixelRatio,
      _2888: x0 => x0.performance,
      _2892: x0 => x0.sessionStorage,
      _2893: x0 => x0.localStorage,
      _2901: (x0,x1) => { x0.href = x1 },
      _2907: x0 => x0.hostname,
      _2911: x0 => x0.pathname,
      _2913: x0 => x0.search,
      _2915: x0 => x0.hash,
      _3067: x0 => x0.data,
      _3114: (x0,x1) => { x0.onmessage = x1 },
      _3439: x0 => x0.readyState,
      _3448: x0 => x0.protocol,
      _3452: (x0,x1) => { x0.binaryType = x1 },
      _3455: x0 => x0.code,
      _3456: x0 => x0.reason,
      _5115: x0 => x0.type,
      _5116: x0 => x0.target,
      _5164: x0 => x0.length,
      _5166: x0 => x0.length,
      _5170: (x0,x1) => { x0.childList = x1 },
      _5176: (x0,x1) => { x0.subtree = x1 },
      _5201: x0 => x0.nodeType,
      _5204: x0 => x0.isConnected,
      _5206: x0 => x0.parentNode,
      _5207: x0 => x0.parentElement,
      _5208: x0 => x0.childNodes,
      _5209: x0 => x0.firstChild,
      _5210: x0 => x0.lastChild,
      _5212: x0 => x0.nextSibling,
      _5215: x0 => x0.textContent,
      _5216: (x0,x1) => { x0.textContent = x1 },
      _5220: () => globalThis.document,
      _5277: x0 => x0.documentElement,
      _5293: x0 => x0.readyState,
      _5295: (x0,x1) => { x0.title = x1 },
      _5298: x0 => x0.body,
      _5311: x0 => x0.hidden,
      _5341: x0 => x0.activeElement,
      _5622: x0 => x0.tagName,
      _5624: (x0,x1) => { x0.id = x1 },
      _5625: x0 => x0.className,
      _5626: (x0,x1) => { x0.className = x1 },
      _5627: x0 => x0.classList,
      _5633: x0 => x0.scrollTop,
      _5634: (x0,x1) => { x0.scrollTop = x1 },
      _5638: x0 => x0.scrollHeight,
      _5641: x0 => x0.clientWidth,
      _5642: x0 => x0.clientHeight,
      _5647: x0 => x0.innerHTML,
      _5648: (x0,x1) => { x0.innerHTML = x1 },
      _5651: x0 => x0.children,
      _5653: x0 => x0.lastElementChild,
      _5655: x0 => x0.previousElementSibling,
      _5656: x0 => x0.nextElementSibling,
      _5953: x0 => x0.clientX,
      _5954: x0 => x0.clientY,
      _6020: x0 => x0.deltaY,
      _6052: x0 => x0.key,
      _6053: x0 => x0.code,
      _6057: x0 => x0.altKey,
      _6128: x0 => x0.clientX,
      _6129: x0 => x0.clientY,
      _6139: x0 => x0.length,
      _6148: x0 => x0.touches,
      _6187: x0 => x0.pointerId,
      _6412: x0 => x0.style,
      _7163: x0 => x0.length,
      _7671: x0 => x0.ok,
      _9684: (x0,x1) => { x0.cssText = x1 },
      _9692: (x0,x1) => { x0.alignItems = x1 },
      _9738: (x0,x1) => { x0.backfaceVisibility = x1 },
      _9740: (x0,x1) => { x0.background = x1 },
      _9748: (x0,x1) => { x0.backgroundColor = x1 },
      _9750: (x0,x1) => { x0.backgroundImage = x1 },
      _9754: (x0,x1) => { x0.backgroundPosition = x1 },
      _9766: (x0,x1) => { x0.backgroundSize = x1 },
      _9794: (x0,x1) => { x0.border = x1 },
      _9824: (x0,x1) => { x0.borderBottom = x1 },
      _9910: (x0,x1) => { x0.borderRadius = x1 },
      _9946: (x0,x1) => { x0.bottom = x1 },
      _9950: (x0,x1) => { x0.boxShadow = x1 },
      _9962: (x0,x1) => { x0.boxSizing = x1 },
      _9990: (x0,x1) => { x0.color = x1 },
      _10062: (x0,x1) => { x0.cursor = x1 },
      _10071: x0 => x0.display,
      _10072: (x0,x1) => { x0.display = x1 },
      _10104: (x0,x1) => { x0.flex = x1 },
      _10108: (x0,x1) => { x0.flexDirection = x1 },
      _10112: (x0,x1) => { x0.flexGrow = x1 },
      _10116: (x0,x1) => { x0.flexWrap = x1 },
      _10136: (x0,x1) => { x0.fontFamily = x1 },
      _10148: (x0,x1) => { x0.fontSize = x1 },
      _10184: (x0,x1) => { x0.fontWeight = x1 },
      _10194: (x0,x1) => { x0.gap = x1 },
      _10230: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10235: x0 => x0.height,
      _10236: (x0,x1) => { x0.height = x1 },
      _10268: (x0,x1) => { x0.inset = x1 },
      _10286: (x0,x1) => { x0.justifyContent = x1 },
      _10292: (x0,x1) => { x0.left = x1 },
      _10294: (x0,x1) => { x0.letterSpacing = x1 },
      _10304: (x0,x1) => { x0.lineHeight = x1 },
      _10314: (x0,x1) => { x0.listStyle = x1 },
      _10322: (x0,x1) => { x0.margin = x1 },
      _10330: (x0,x1) => { x0.marginBottom = x1 },
      _10340: (x0,x1) => { x0.marginLeft = x1 },
      _10344: (x0,x1) => { x0.marginTop = x1 },
      _10408: (x0,x1) => { x0.maxWidth = x1 },
      _10412: (x0,x1) => { x0.minHeight = x1 },
      _10418: (x0,x1) => { x0.minWidth = x1 },
      _10430: (x0,x1) => { x0.objectFit = x1 },
      _10448: (x0,x1) => { x0.opacity = x1 },
      _10454: (x0,x1) => { x0.outline = x1 },
      _10464: (x0,x1) => { x0.overflow = x1 },
      _10498: (x0,x1) => { x0.overflowY = x1 },
      _10512: (x0,x1) => { x0.padding = x1 },
      _10520: (x0,x1) => { x0.paddingBottom = x1 },
      _10532: (x0,x1) => { x0.paddingTop = x1 },
      _10550: (x0,x1) => { x0.perspective = x1 },
      _10552: (x0,x1) => { x0.perspectiveOrigin = x1 },
      _10560: (x0,x1) => { x0.pointerEvents = x1 },
      _10562: (x0,x1) => { x0.position = x1 },
      _10592: (x0,x1) => { x0.right = x1 },
      _10772: (x0,x1) => { x0.textAlign = x1 },
      _10788: (x0,x1) => { x0.textDecoration = x1 },
      _10854: (x0,x1) => { x0.top = x1 },
      _10858: (x0,x1) => { x0.transform = x1 },
      _10862: (x0,x1) => { x0.transformOrigin = x1 },
      _10864: (x0,x1) => { x0.transformStyle = x1 },
      _10866: (x0,x1) => { x0.transition = x1 },
      _10882: (x0,x1) => { x0.userSelect = x1 },
      _10918: (x0,x1) => { x0.whiteSpace = x1 },
      _10926: (x0,x1) => { x0.width = x1 },
      _10953: x0 => x0.zIndex,
      _10954: (x0,x1) => { x0.zIndex = x1 },
      _11294: x0 => x0.name,
      _11629: x0 => x0.top,
      _11632: x0 => x0.left,
      _11639: x0 => x0.width,
      _11641: x0 => x0.height,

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
