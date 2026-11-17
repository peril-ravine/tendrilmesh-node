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
      _253: (x0,x1) => x0.add(x1),
      _254: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._254(f,arguments.length,x0) }),
      _255: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _256: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._256(f,arguments.length,x0) }),
      _257: (x0,x1) => x0.getContext(x1),
      _258: (x0,x1) => x0.createTextNode(x1),
      _259: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._259(f,arguments.length,x0) }),
      _260: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._260(f,arguments.length,x0) }),
      _261: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._261(f,arguments.length,x0) }),
      _262: x0 => x0.preventDefault(),
      _263: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._263(f,arguments.length,x0) }),
      _264: x0 => x0.now(),
      _265: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _266: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _267: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _268: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _269: x0 => x0.beginPath(),
      _270: (x0,x1,x2) => x0.moveTo(x1,x2),
      _271: (x0,x1,x2) => x0.lineTo(x1,x2),
      _272: x0 => x0.closePath(),
      _273: x0 => x0.fill(),
      _274: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _275: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _276: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _277: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._277(f,arguments.length,x0) }),
      _278: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._278(f,arguments.length,x0) }),
      _279: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._279(f,arguments.length,x0) }),
      _280: x0 => x0.stopPropagation(),
      _281: (x0,x1) => x0.confirm(x1),
      _282: (x0,x1,x2) => x0.setData(x1,x2),
      _283: (x0,x1) => x0.getData(x1),
      _284: (x0,x1) => x0.querySelectorAll(x1),
      _285: (x0,x1) => x0.item(x1),
      _286: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._286(f,arguments.length,x0) }),
      _287: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._287(f,arguments.length,x0) }),
      _288: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._288(f,arguments.length,x0) }),
      _289: (x0,x1) => x0.querySelector(x1),
      _290: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._290(f,arguments.length,x0) }),
      _291: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._291(f,arguments.length,x0) }),
      _292: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._292(f,arguments.length,x0) }),
      _293: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._293(f,arguments.length,x0) }),
      _294: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._294(f,arguments.length,x0) }),
      _295: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._295(f,arguments.length,x0) }),
      _296: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._296(f,arguments.length,x0) }),
      _297: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._297(f,arguments.length,x0) }),
      _298: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._298(f,arguments.length,x0) }),
      _299: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._299(f,arguments.length,x0) }),
      _300: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._300(f,arguments.length,x0) }),
      _301: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._301(f,arguments.length,x0) }),
      _302: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._302(f,arguments.length,x0) }),
      _303: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._303(f,arguments.length,x0) }),
      _304: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._304(f,arguments.length,x0) }),
      _305: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._305(f,arguments.length,x0) }),
      _306: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._306(f,arguments.length,x0) }),
      _307: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._307(f,arguments.length,x0) }),
      _308: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._308(f,arguments.length,x0) }),
      _309: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._309(f,arguments.length,x0) }),
      _310: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._310(f,arguments.length,x0) }),
      _311: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._311(f,arguments.length,x0) }),
      _312: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._312(f,arguments.length,x0) }),
      _313: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._313(f,arguments.length,x0) }),
      _314: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._314(f,arguments.length,x0) }),
      _315: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._315(f,arguments.length,x0) }),
      _316: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._316(f,arguments.length,x0) }),
      _317: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._317(f,arguments.length,x0) }),
      _318: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._318(f,arguments.length,x0) }),
      _319: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._319(f,arguments.length,x0) }),
      _320: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._320(f,arguments.length,x0) }),
      _321: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._321(f,arguments.length,x0) }),
      _322: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._322(f,arguments.length,x0) }),
      _323: (x0,x1) => ({method: x0,headers: x1}),
      _324: (x0,x1,x2) => x0.fetch(x1,x2),
      _325: x0 => x0.blob(),
      _326: x0 => globalThis.URL.createObjectURL(x0),
      _327: x0 => x0.click(),
      _328: x0 => globalThis.URL.revokeObjectURL(x0),
      _329: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._329(f,arguments.length,x0) }),
      _330: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._330(f,arguments.length,x0) }),
      _331: (x0,x1) => x0.prepend(x1),
      _332: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._332(f,arguments.length,x0) }),
      _333: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._333(f,arguments.length,x0) }),
      _334: (x0,x1) => x0.item(x1),
      _335: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._335(f,arguments.length,x0) }),
      _336: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._336(f,arguments.length,x0) }),
      _337: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._337(f,arguments.length,x0) }),
      _338: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._338(f,arguments.length,x0) }),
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
      _350: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._350(f,arguments.length,x0) }),
      _351: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._351(f,arguments.length,x0) }),
      _352: (x0,x1) => x0.getAttribute(x1),
      _353: (x0,x1,x2) => x0.toggle(x1,x2),
      _354: (x0,x1) => x0.closest(x1),
      _355: (x0,x1) => x0.hasAttribute(x1),
      _356: (x0,x1,x2) => x0.prompt(x1,x2),
      _357: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._357(f,arguments.length,x0) }),
      _358: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._358(f,arguments.length,x0) }),
      _359: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._359(f,arguments.length,x0) }),
      _360: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._360(f,arguments.length,x0) }),
      _361: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._361(f,arguments.length,x0) }),
      _362: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._362(f,arguments.length,x0) }),
      _363: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._363(f,arguments.length,x0) }),
      _364: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._364(f,arguments.length,x0) }),
      _365: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _366: (x0,x1) => x0.getItem(x1),
      _367: (x0,x1,x2) => x0.setItem(x1,x2),
      _368: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _369: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _370: x0 => x0.stroke(),
      _371: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _372: (x0,x1) => x0.item(x1),
      _373: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._373(f,arguments.length,x0) }),
      _374: x0 => x0.reset(),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._378(f,arguments.length,x0) }),
      _379: x0 => x0.focus(),
      _380: (x0,x1) => x0.contains(x1),
      _381: (x0,x1) => x0.prompt(x1),
      _382: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._382(f,arguments.length,x0) }),
      _383: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._383(f,arguments.length,x0) }),
      _384: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._384(f,arguments.length,x0) }),
      _385: (x0,x1,x2) => x0.insertBefore(x1,x2),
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
      _401: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._401(f,arguments.length,x0) }),
      _402: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._402(f,arguments.length,x0) }),
      _403: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._403(f,arguments.length,x0) }),
      _404: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._404(f,arguments.length,x0) }),
      _405: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._405(f,arguments.length,x0) }),
      _406: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._406(f,arguments.length,x0) }),
      _407: (x0,x1) => x0.namedItem(x1),
      _408: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._408(f,arguments.length,x0) }),
      _409: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._409(f,arguments.length,x0) }),
      _410: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._410(f,arguments.length,x0) }),
      _411: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._411(f,arguments.length,x0) }),
      _412: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._412(f,arguments.length,x0) }),
      _413: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._413(f,arguments.length,x0) }),
      _414: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._414(f,arguments.length,x0) }),
      _415: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._415(f,arguments.length,x0) }),
      _416: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._416(f,arguments.length,x0) }),
      _417: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._417(f,arguments.length,x0) }),
      _418: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._418(f,arguments.length,x0) }),
      _419: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._419(f,arguments.length,x0) }),
      _420: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._420(f,arguments.length,x0) }),
      _421: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._421(f,arguments.length,x0) }),
      _422: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._422(f,arguments.length,x0) }),
      _423: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._423(f,arguments.length,x0) }),
      _424: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._424(f,arguments.length,x0) }),
      _425: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._425(f,arguments.length,x0) }),
      _426: x0 => new MessageEvent(x0),
      _427: (x0,x1) => x0.dispatchEvent(x1),
      _428: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._428(f,arguments.length,x0) }),
      _429: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._429(f,arguments.length,x0) }),
      _430: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._430(f,arguments.length,x0) }),
      _431: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._431(f,arguments.length,x0) }),
      _432: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._432(f,arguments.length,x0) }),
      _433: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._433(f,arguments.length,x0) }),
      _434: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._434(f,arguments.length,x0) }),
      _435: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._435(f,arguments.length,x0) }),
      _436: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._436(f,arguments.length,x0) }),
      _437: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._437(f,arguments.length,x0) }),
      _438: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._438(f,arguments.length,x0) }),
      _439: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._439(f,arguments.length,x0) }),
      _440: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._440(f,arguments.length,x0) }),
      _441: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._441(f,arguments.length,x0) }),
      _442: (x0,x1) => x0.alert(x1),
      _443: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._443(f,arguments.length,x0) }),
      _444: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._444(f,arguments.length,x0) }),
      _445: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._445(f,arguments.length,x0) }),
      _446: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._446(f,arguments.length,x0) }),
      _447: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._447(f,arguments.length,x0) }),
      _448: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._448(f,arguments.length,x0) }),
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
      _465: (x0,x1) => x0.removeChild(x1),
      _466: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._466(f,arguments.length,x0) }),
      _467: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._467(f,arguments.length,x0) }),
      _468: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._468(f,arguments.length,x0) }),
      _469: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._469(f,arguments.length,x0) }),
      _470: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._470(f,arguments.length,x0) }),
      _471: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._471(f,arguments.length,x0) }),
      _472: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._472(f,arguments.length,x0) }),
      _473: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._473(f,arguments.length,x0) }),
      _474: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._474(f,arguments.length,x0) }),
      _475: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._475(f,arguments.length,x0) }),
      _476: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._476(f,arguments.length,x0) }),
      _477: x0 => new BroadcastChannel(x0),
      _478: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._478(f,arguments.length,x0) }),
      _479: (x0,x1) => x0.postMessage(x1),
      _480: x0 => x0.close(),
      _481: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _482: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._482(f,arguments.length,x0) }),
      _483: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._483(f,arguments.length,x0) }),
      _484: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._484(f,arguments.length,x0) }),
      _485: (x0,x1) => x0.querySelectorAll(x1),
      _486: (x0,x1,x2) => x0.setProperty(x1,x2),
      _487: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._487(f,arguments.length,x0) }),
      _488: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._488(f,arguments.length,x0) }),
      _489: (x0,x1) => x0.requestAnimationFrame(x1),
      _490: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._490(f,arguments.length,x0) }),
      _491: (x0,x1) => x0.cancelAnimationFrame(x1),
      _492: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._492(f,arguments.length,x0) }),
      _493: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._493(f,arguments.length,x0) }),
      _494: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._494(f,arguments.length,x0) }),
      _495: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._495(f,arguments.length,x0) }),
      _496: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._496(f,arguments.length,x0) }),
      _497: (x0,x1) => x0.removeAttribute(x1),
      _498: (x0,x1) => x0.toggle(x1),
      _499: x0 => x0.save(),
      _500: x0 => x0.clip(),
      _501: x0 => x0.restore(),
      _502: (x0,x1) => x0.remove(x1),
      _503: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _504: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _505: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._505(f,arguments.length,x0) }),
      _506: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._506(f,arguments.length,x0) }),
      _507: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._507(f,arguments.length,x0) }),
      _508: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._508(f,arguments.length,x0) }),
      _509: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._509(f,arguments.length,x0) }),
      _510: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._510(f,arguments.length,x0) }),
      _511: (x0,x1) => x0.removeItem(x1),
      _512: x0 => x0.reload(),
      _513: x0 => x0.print(),
      _514: () => new XMLHttpRequest(),
      _517: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _518: (x0,x1) => x0.send(x1),
      _519: x0 => x0.send(),
      _521: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._521(f,arguments.length,x0) }),
      _522: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._522(f,arguments.length,x0) }),
      _523: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _524: (x0,x1,x2,x3) => x0.removeEventListener(x1,x2,x3),
      _528: (x0,x1) => new WebSocket(x0,x1),
      _529: (x0,x1) => x0.send(x1),
      _530: (x0,x1,x2) => x0.close(x1,x2),
      _532: x0 => x0.close(),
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
      _546: x0 => x0.disconnect(),
      _547: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._547(f,arguments.length,x0,x1) }),
      _548: x0 => new MutationObserver(x0),
      _549: () => ({}),
      _550: (x0,x1,x2) => x0.observe(x1,x2),
      _551: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._551(f,arguments.length,x0) }),
      _552: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._552(f,arguments.length,x0) }),
      _553: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._553(f,arguments.length,x0) }),
      _554: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._554(f,arguments.length,x0) }),
      _555: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._555(f,arguments.length,x0) }),
      _556: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._556(f,arguments.length,x0) }),
      _557: (x0,x1) => x0.contains(x1),
      _558: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._558(f,arguments.length,x0) }),
      _559: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._559(f,arguments.length,x0) }),
      _560: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._560(f,arguments.length,x0) }),
      _561: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._561(f,arguments.length,x0) }),
      _562: x0 => x0.getBoundingClientRect(),
      _563: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._563(f,arguments.length,x0) }),
      _564: (x0,x1) => x0.setPointerCapture(x1),
      _565: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._565(f,arguments.length,x0) }),
      _566: (x0,x1) => x0.hasPointerCapture(x1),
      _567: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._567(f,arguments.length,x0) }),
      _568: (x0,x1) => x0.setLineDash(x1),
      _569: (x0,x1,x2) => x0.translate(x1,x2),
      _570: (x0,x1) => x0.rotate(x1),
      _571: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
      _572: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._572(f,arguments.length,x0) }),
      _573: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._573(f,arguments.length,x0) }),
      _574: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._574(f,arguments.length,x0) }),
      _575: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._575(f,arguments.length,x0) }),
      _576: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._576(f,arguments.length,x0) }),
      _577: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._577(f,arguments.length,x0) }),
      _578: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._578(f,arguments.length,x0) }),
      _579: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _580: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._580(f,arguments.length,x0) }),
      _581: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._581(f,arguments.length,x0) }),
      _582: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._582(f,arguments.length,x0) }),
      _583: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._583(f,arguments.length,x0) }),
      _584: (module,f) => finalizeWrapper(f, function() { return module.exports._584(f,arguments.length) }),
      _585: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _586: (module,f) => finalizeWrapper(f, function() { return module.exports._586(f,arguments.length) }),
      _587: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._587(f,arguments.length,x0) }),
      _588: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._588(f,arguments.length,x0) }),
      _589: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._589(f,arguments.length,x0) }),
      _590: x0 => x0.hasChildNodes(),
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
      _629: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._629(f,arguments.length,x0) }),
      _630: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._630(f,arguments.length,x0) }),
      _631: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._631(f,arguments.length,x0) }),
      _632: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._632(f,arguments.length,x0) }),
      _633: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._633(f,arguments.length,x0) }),
      _634: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
      _635: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._635(f,arguments.length,x0) }),
      _636: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._636(f,arguments.length,x0) }),
      _637: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._637(f,arguments.length,x0) }),
      _638: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._638(f,arguments.length,x0) }),
      _639: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._639(f,arguments.length,x0) }),
      _640: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._640(f,arguments.length,x0) }),
      _641: (x0,x1,x2) => x0.scale(x1,x2),
      _642: (x0,x1) => x0.getComputedStyle(x1),
      _643: (x0,x1) => x0.getPropertyValue(x1),
      _644: x0 => x0.play(),
      _645: x0 => x0.pause(),
      _646: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._646(f,arguments.length,x0) }),
      _647: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._647(f,arguments.length,x0) }),
      _648: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._648(f,arguments.length,x0) }),
      _649: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._649(f,arguments.length,x0) }),
      _650: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._650(f,arguments.length,x0) }),
      _651: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._651(f,arguments.length,x0) }),
      _652: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._652(f,arguments.length,x0) }),
      _653: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._653(f,arguments.length,x0) }),
      _654: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._654(f,arguments.length,x0) }),
      _655: (x0,x1,x2) => x0.removeEventListener(x1,x2),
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
      _685: x0 => new CustomEvent(x0),
      _686: (x0,x1,x2) => x0.open(x1,x2),
      _687: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._687(f,arguments.length,x0) }),
      _688: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._688(f,arguments.length,x0) }),
      _689: () => new FormData(),
      _690: (x0,x1,x2) => x0.append(x1,x2),
      _691: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._691(f,arguments.length,x0) }),
      _692: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._692(f,arguments.length,x0) }),
      _695: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._695(f,arguments.length,x0) }),
      _696: o => o instanceof Array,
      _702: (a, s) => a.join(s),
      _706: a => a.length,
      _708: (a, i) => a[i],
      _711: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _714: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _715: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _716: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _717: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _718: o => o instanceof Uint8ClampedArray,
      _719: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _720: o => o instanceof Uint16Array,
      _721: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _722: o => o instanceof Int16Array,
      _723: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _724: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _725: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _726: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _727: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _730: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _731: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _732: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _733: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _734: (a, i) => a.push(i),
      _735: (t, s) => t.set(s),
      _737: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _739: o => o.buffer,
      _740: o => o.byteOffset,
      _741: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _742: (b, o) => new DataView(b, o),
      _743: (b, o, l) => new DataView(b, o, l),
      _744: Function.prototype.call.bind(DataView.prototype.getUint8),
      _745: Function.prototype.call.bind(DataView.prototype.setUint8),
      _746: Function.prototype.call.bind(DataView.prototype.getInt8),
      _747: Function.prototype.call.bind(DataView.prototype.setInt8),
      _748: Function.prototype.call.bind(DataView.prototype.getUint16),
      _749: Function.prototype.call.bind(DataView.prototype.setUint16),
      _750: Function.prototype.call.bind(DataView.prototype.getInt16),
      _751: Function.prototype.call.bind(DataView.prototype.setInt16),
      _752: Function.prototype.call.bind(DataView.prototype.getUint32),
      _753: Function.prototype.call.bind(DataView.prototype.setUint32),
      _754: Function.prototype.call.bind(DataView.prototype.getInt32),
      _755: Function.prototype.call.bind(DataView.prototype.setInt32),
      _760: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _761: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _762: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _763: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _764: Function.prototype.call.bind(Number.prototype.toString),
      _765: Function.prototype.call.bind(BigInt.prototype.toString),
      _766: Function.prototype.call.bind(Number.prototype.toString),
      _767: (d, digits) => d.toFixed(digits),
      _770: (d, precision) => d.toPrecision(precision),
      _805: (x0,x1) => { x0.onerror = x1 },
      _807: (x0,x1) => { x0.onload = x1 },
      _824: x0 => x0.status,
      _829: x0 => x0.responseText,
      _872: (x0,x1) => { x0.title = x1 },
      _887: (x0,x1) => { x0.draggable = x1 },
      _893: (x0,x1) => { x0.innerText = x1 },
      _901: x0 => x0.offsetWidth,
      _902: x0 => x0.offsetHeight,
      _903: x0 => x0.style,
      _1044: (x0,x1) => { x0.onwheel = x1 },
      _1066: (x0,x1) => { x0.onpointerdown = x1 },
      _1068: (x0,x1) => { x0.onpointermove = x1 },
      _1100: x0 => x0.dataset,
      _1106: (x0,x1) => { x0.tabIndex = x1 },
      _1107: (x0,x1) => x0[x1],
      _1108: (x0,x1,x2) => { x0[x1] = x2 },
      _1156: x0 => x0.content,
      _1260: (x0,x1) => { x0.target = x1 },
      _1262: (x0,x1) => { x0.download = x1 },
      _1266: (x0,x1) => { x0.rel = x1 },
      _1287: (x0,x1) => { x0.href = x1 },
      _1333: (x0,x1) => { x0.alt = x1 },
      _1335: (x0,x1) => { x0.src = x1 },
      _1359: (x0,x1) => { x0.loading = x1 },
      _1380: (x0,x1) => { x0.src = x1 },
      _1387: (x0,x1) => { x0.allow = x1 },
      _1509: (x0,x1) => { x0.src = x1 },
      _1517: (x0,x1) => { x0.preload = x1 },
      _1521: x0 => x0.currentTime,
      _1522: (x0,x1) => { x0.currentTime = x1 },
      _1523: x0 => x0.duration,
      _1524: x0 => x0.paused,
      _1539: (x0,x1) => { x0.controls = x1 },
      _1759: (x0,x1) => { x0.colSpan = x1 },
      _1813: x0 => x0.elements,
      _1817: (x0,x1) => { x0.htmlFor = x1 },
      _1829: (x0,x1) => { x0.accept = x1 },
      _1833: (x0,x1) => { x0.autocomplete = x1 },
      _1836: x0 => x0.checked,
      _1837: (x0,x1) => { x0.checked = x1 },
      _1841: (x0,x1) => { x0.disabled = x1 },
      _1843: x0 => x0.files,
      _1861: (x0,x1) => { x0.max = x1 },
      _1863: (x0,x1) => { x0.maxLength = x1 },
      _1865: (x0,x1) => { x0.min = x1 },
      _1870: x0 => x0.name,
      _1871: (x0,x1) => { x0.name = x1 },
      _1875: (x0,x1) => { x0.placeholder = x1 },
      _1879: (x0,x1) => { x0.required = x1 },
      _1885: (x0,x1) => { x0.step = x1 },
      _1886: x0 => x0.type,
      _1887: (x0,x1) => { x0.type = x1 },
      _1890: x0 => x0.value,
      _1891: (x0,x1) => { x0.value = x1 },
      _1902: x0 => x0.selectionStart,
      _1925: (x0,x1) => { x0.disabled = x1 },
      _1940: (x0,x1) => { x0.type = x1 },
      _1980: x0 => x0.value,
      _1981: (x0,x1) => { x0.value = x1 },
      _1999: (x0,x1) => { x0.selected = x1 },
      _2001: (x0,x1) => { x0.value = x1 },
      _2003: (x0,x1) => { x0.text = x1 },
      _2021: (x0,x1) => { x0.maxLength = x1 },
      _2024: x0 => x0.name,
      _2025: (x0,x1) => { x0.name = x1 },
      _2027: (x0,x1) => { x0.placeholder = x1 },
      _2031: (x0,x1) => { x0.required = x1 },
      _2033: (x0,x1) => { x0.rows = x1 },
      _2039: x0 => x0.value,
      _2040: (x0,x1) => { x0.value = x1 },
      _2126: x0 => x0.open,
      _2162: x0 => x0.content,
      _2182: x0 => x0.width,
      _2183: (x0,x1) => { x0.width = x1 },
      _2184: x0 => x0.height,
      _2185: (x0,x1) => { x0.height = x1 },
      _2231: (x0,x1) => { x0.strokeStyle = x1 },
      _2233: (x0,x1) => { x0.fillStyle = x1 },
      _2245: (x0,x1) => { x0.lineWidth = x1 },
      _2247: (x0,x1) => { x0.lineCap = x1 },
      _2255: (x0,x1) => { x0.font = x1 },
      _2257: (x0,x1) => { x0.textAlign = x1 },
      _2259: (x0,x1) => { x0.textBaseline = x1 },
      _2563: (x0,x1) => { x0.dropEffect = x1 },
      _2565: (x0,x1) => { x0.effectAllowed = x1 },
      _2580: x0 => x0.dataTransfer,
      _2584: () => globalThis.window,
      _2621: x0 => x0.location,
      _2622: x0 => x0.history,
      _2646: x0 => x0.innerWidth,
      _2656: x0 => x0.devicePixelRatio,
      _2899: x0 => x0.performance,
      _2904: x0 => x0.localStorage,
      _2912: (x0,x1) => { x0.href = x1 },
      _2918: x0 => x0.hostname,
      _2922: x0 => x0.pathname,
      _2926: x0 => x0.hash,
      _3078: x0 => x0.data,
      _3125: (x0,x1) => { x0.onmessage = x1 },
      _3450: x0 => x0.readyState,
      _3459: x0 => x0.protocol,
      _3463: (x0,x1) => { x0.binaryType = x1 },
      _3466: x0 => x0.code,
      _3467: x0 => x0.reason,
      _5134: x0 => x0.type,
      _5135: x0 => x0.target,
      _5184: x0 => x0.length,
      _5186: x0 => x0.length,
      _5190: (x0,x1) => { x0.childList = x1 },
      _5196: (x0,x1) => { x0.subtree = x1 },
      _5221: x0 => x0.nodeType,
      _5224: x0 => x0.isConnected,
      _5226: x0 => x0.parentNode,
      _5227: x0 => x0.parentElement,
      _5228: x0 => x0.childNodes,
      _5229: x0 => x0.firstChild,
      _5232: x0 => x0.nextSibling,
      _5236: (x0,x1) => { x0.textContent = x1 },
      _5240: () => globalThis.document,
      _5297: x0 => x0.documentElement,
      _5313: x0 => x0.readyState,
      _5315: (x0,x1) => { x0.title = x1 },
      _5318: x0 => x0.body,
      _5331: x0 => x0.hidden,
      _5361: x0 => x0.activeElement,
      _5641: x0 => x0.tagName,
      _5643: (x0,x1) => { x0.id = x1 },
      _5645: (x0,x1) => { x0.className = x1 },
      _5646: x0 => x0.classList,
      _5652: x0 => x0.scrollTop,
      _5653: (x0,x1) => { x0.scrollTop = x1 },
      _5657: x0 => x0.scrollHeight,
      _5660: x0 => x0.clientWidth,
      _5661: x0 => x0.clientHeight,
      _5666: x0 => x0.innerHTML,
      _5667: (x0,x1) => { x0.innerHTML = x1 },
      _5670: x0 => x0.children,
      _5672: x0 => x0.lastElementChild,
      _5674: x0 => x0.previousElementSibling,
      _5972: x0 => x0.clientX,
      _5973: x0 => x0.clientY,
      _6039: x0 => x0.deltaY,
      _6071: x0 => x0.key,
      _6072: x0 => x0.code,
      _6207: x0 => x0.pointerId,
      _7184: x0 => x0.length,
      _7692: x0 => x0.ok,
      _9710: (x0,x1) => { x0.cssText = x1 },
      _9718: (x0,x1) => { x0.alignItems = x1 },
      _9764: (x0,x1) => { x0.backfaceVisibility = x1 },
      _9766: (x0,x1) => { x0.background = x1 },
      _9774: (x0,x1) => { x0.backgroundColor = x1 },
      _9776: (x0,x1) => { x0.backgroundImage = x1 },
      _9780: (x0,x1) => { x0.backgroundPosition = x1 },
      _9792: (x0,x1) => { x0.backgroundSize = x1 },
      _9820: (x0,x1) => { x0.border = x1 },
      _9850: (x0,x1) => { x0.borderBottom = x1 },
      _9924: (x0,x1) => { x0.borderLeft = x1 },
      _9936: (x0,x1) => { x0.borderRadius = x1 },
      _9938: (x0,x1) => { x0.borderRight = x1 },
      _9956: (x0,x1) => { x0.borderTop = x1 },
      _9972: (x0,x1) => { x0.bottom = x1 },
      _9976: (x0,x1) => { x0.boxShadow = x1 },
      _9988: (x0,x1) => { x0.boxSizing = x1 },
      _10016: (x0,x1) => { x0.color = x1 },
      _10088: (x0,x1) => { x0.cursor = x1 },
      _10097: x0 => x0.display,
      _10098: (x0,x1) => { x0.display = x1 },
      _10130: (x0,x1) => { x0.flex = x1 },
      _10134: (x0,x1) => { x0.flexDirection = x1 },
      _10138: (x0,x1) => { x0.flexGrow = x1 },
      _10140: (x0,x1) => { x0.flexShrink = x1 },
      _10142: (x0,x1) => { x0.flexWrap = x1 },
      _10162: (x0,x1) => { x0.fontFamily = x1 },
      _10174: (x0,x1) => { x0.fontSize = x1 },
      _10210: (x0,x1) => { x0.fontWeight = x1 },
      _10220: (x0,x1) => { x0.gap = x1 },
      _10256: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10261: x0 => x0.height,
      _10262: (x0,x1) => { x0.height = x1 },
      _10294: (x0,x1) => { x0.inset = x1 },
      _10312: (x0,x1) => { x0.justifyContent = x1 },
      _10318: (x0,x1) => { x0.left = x1 },
      _10320: (x0,x1) => { x0.letterSpacing = x1 },
      _10330: (x0,x1) => { x0.lineHeight = x1 },
      _10340: (x0,x1) => { x0.listStyle = x1 },
      _10346: (x0,x1) => { x0.listStyleType = x1 },
      _10348: (x0,x1) => { x0.margin = x1 },
      _10356: (x0,x1) => { x0.marginBottom = x1 },
      _10366: (x0,x1) => { x0.marginLeft = x1 },
      _10368: (x0,x1) => { x0.marginRight = x1 },
      _10370: (x0,x1) => { x0.marginTop = x1 },
      _10428: (x0,x1) => { x0.maxHeight = x1 },
      _10434: (x0,x1) => { x0.maxWidth = x1 },
      _10438: (x0,x1) => { x0.minHeight = x1 },
      _10444: (x0,x1) => { x0.minWidth = x1 },
      _10456: (x0,x1) => { x0.objectFit = x1 },
      _10474: (x0,x1) => { x0.opacity = x1 },
      _10490: (x0,x1) => { x0.overflow = x1 },
      _10524: (x0,x1) => { x0.overflowY = x1 },
      _10538: (x0,x1) => { x0.padding = x1 },
      _10546: (x0,x1) => { x0.paddingBottom = x1 },
      _10554: (x0,x1) => { x0.paddingLeft = x1 },
      _10558: (x0,x1) => { x0.paddingTop = x1 },
      _10576: (x0,x1) => { x0.perspective = x1 },
      _10578: (x0,x1) => { x0.perspectiveOrigin = x1 },
      _10586: (x0,x1) => { x0.pointerEvents = x1 },
      _10588: (x0,x1) => { x0.position = x1 },
      _10618: (x0,x1) => { x0.right = x1 },
      _10798: (x0,x1) => { x0.textAlign = x1 },
      _10814: (x0,x1) => { x0.textDecoration = x1 },
      _10854: (x0,x1) => { x0.textOverflow = x1 },
      _10866: (x0,x1) => { x0.textTransform = x1 },
      _10880: (x0,x1) => { x0.top = x1 },
      _10884: (x0,x1) => { x0.transform = x1 },
      _10888: (x0,x1) => { x0.transformOrigin = x1 },
      _10890: (x0,x1) => { x0.transformStyle = x1 },
      _10892: (x0,x1) => { x0.transition = x1 },
      _10908: (x0,x1) => { x0.userSelect = x1 },
      _10944: (x0,x1) => { x0.whiteSpace = x1 },
      _10952: (x0,x1) => { x0.width = x1 },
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
