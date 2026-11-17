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
      _259: (x0,x1) => x0.getContext(x1),
      _260: (x0,x1) => x0.createTextNode(x1),
      _261: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._261(f,arguments.length,x0) }),
      _262: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._262(f,arguments.length,x0) }),
      _263: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._263(f,arguments.length,x0) }),
      _264: x0 => x0.preventDefault(),
      _265: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._265(f,arguments.length,x0) }),
      _266: x0 => x0.now(),
      _267: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _268: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _269: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _270: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _271: x0 => x0.beginPath(),
      _272: (x0,x1,x2) => x0.moveTo(x1,x2),
      _273: (x0,x1,x2) => x0.lineTo(x1,x2),
      _274: x0 => x0.closePath(),
      _275: x0 => x0.fill(),
      _276: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _277: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _278: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _279: (x0,x1) => x0.querySelectorAll(x1),
      _280: (x0,x1) => x0.item(x1),
      _281: (x0,x1) => x0.getAttribute(x1),
      _282: (x0,x1,x2) => x0.toggle(x1,x2),
      _283: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _284: (x0,x1) => x0.closest(x1),
      _285: (x0,x1) => x0.hasAttribute(x1),
      _286: (x0,x1,x2) => x0.prompt(x1,x2),
      _287: (x0,x1) => x0.querySelector(x1),
      _288: (x0,x1) => x0.item(x1),
      _289: (x0,x1) => ({method: x0,headers: x1}),
      _290: (x0,x1,x2) => x0.fetch(x1,x2),
      _291: x0 => x0.blob(),
      _292: x0 => globalThis.URL.createObjectURL(x0),
      _293: x0 => x0.click(),
      _294: x0 => globalThis.URL.revokeObjectURL(x0),
      _295: (x0,x1) => x0.confirm(x1),
      _296: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._296(f,arguments.length,x0) }),
      _297: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._297(f,arguments.length,x0) }),
      _298: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._298(f,arguments.length,x0) }),
      _299: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._299(f,arguments.length,x0) }),
      _300: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._300(f,arguments.length,x0) }),
      _301: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._301(f,arguments.length,x0) }),
      _302: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._302(f,arguments.length,x0) }),
      _303: (x0,x1,x2) => x0.setData(x1,x2),
      _304: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._304(f,arguments.length,x0) }),
      _305: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._305(f,arguments.length,x0) }),
      _306: (x0,x1) => x0.getData(x1),
      _307: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._307(f,arguments.length,x0) }),
      _308: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._308(f,arguments.length,x0) }),
      _309: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._309(f,arguments.length,x0) }),
      _310: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._310(f,arguments.length,x0) }),
      _311: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._311(f,arguments.length,x0) }),
      _312: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._312(f,arguments.length,x0) }),
      _313: (x0,x1) => x0.getItem(x1),
      _314: (x0,x1,x2) => x0.setItem(x1,x2),
      _315: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _316: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _317: x0 => x0.stroke(),
      _318: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _319: (x0,x1) => x0.item(x1),
      _320: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._320(f,arguments.length,x0) }),
      _321: x0 => x0.reset(),
      _322: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._322(f,arguments.length,x0) }),
      _323: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._323(f,arguments.length,x0) }),
      _324: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._324(f,arguments.length,x0) }),
      _325: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._325(f,arguments.length,x0) }),
      _326: x0 => x0.focus(),
      _327: (x0,x1) => x0.contains(x1),
      _328: (x0,x1) => x0.prompt(x1),
      _329: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._329(f,arguments.length,x0) }),
      _330: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._330(f,arguments.length,x0) }),
      _331: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._331(f,arguments.length,x0) }),
      _332: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _333: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._333(f,arguments.length,x0) }),
      _334: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._334(f,arguments.length,x0) }),
      _335: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._335(f,arguments.length,x0) }),
      _336: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._336(f,arguments.length,x0) }),
      _337: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._337(f,arguments.length,x0) }),
      _338: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._338(f,arguments.length,x0) }),
      _339: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._339(f,arguments.length,x0) }),
      _340: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._340(f,arguments.length,x0) }),
      _341: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._341(f,arguments.length,x0) }),
      _342: x0 => new BroadcastChannel(x0),
      _343: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._343(f,arguments.length,x0) }),
      _344: (x0,x1) => x0.removeChild(x1),
      _345: (x0,x1) => x0.postMessage(x1),
      _346: x0 => x0.close(),
      _347: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _348: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._348(f,arguments.length,x0) }),
      _349: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._349(f,arguments.length,x0) }),
      _350: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._350(f,arguments.length,x0) }),
      _351: (x0,x1) => x0.querySelectorAll(x1),
      _352: (x0,x1,x2) => x0.setProperty(x1,x2),
      _353: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._353(f,arguments.length,x0) }),
      _354: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._354(f,arguments.length,x0) }),
      _355: (x0,x1) => x0.requestAnimationFrame(x1),
      _356: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._356(f,arguments.length,x0) }),
      _357: (x0,x1) => x0.cancelAnimationFrame(x1),
      _358: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._358(f,arguments.length,x0) }),
      _359: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._359(f,arguments.length,x0) }),
      _360: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._360(f,arguments.length,x0) }),
      _361: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._361(f,arguments.length,x0) }),
      _362: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._362(f,arguments.length,x0) }),
      _363: (x0,x1) => x0.removeAttribute(x1),
      _364: (x0,x1) => x0.toggle(x1),
      _365: x0 => x0.save(),
      _366: x0 => x0.clip(),
      _367: x0 => x0.restore(),
      _368: (x0,x1) => x0.remove(x1),
      _369: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _370: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _371: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._371(f,arguments.length,x0) }),
      _372: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._372(f,arguments.length,x0) }),
      _373: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._373(f,arguments.length,x0) }),
      _374: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._374(f,arguments.length,x0) }),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (x0,x1) => x0.removeItem(x1),
      _378: x0 => x0.print(),
      _379: () => new XMLHttpRequest(),
      _382: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _383: (x0,x1) => x0.send(x1),
      _384: x0 => x0.send(),
      _386: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._386(f,arguments.length,x0) }),
      _387: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._387(f,arguments.length,x0) }),
      _388: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _389: (x0,x1,x2,x3) => x0.removeEventListener(x1,x2,x3),
      _391: x0 => x0.stopPropagation(),
      _394: (x0,x1) => new WebSocket(x0,x1),
      _395: (x0,x1) => x0.send(x1),
      _396: (x0,x1,x2) => x0.close(x1,x2),
      _398: x0 => x0.close(),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._401(f,arguments.length,x0) }),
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
      _412: x0 => x0.disconnect(),
      _413: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._413(f,arguments.length,x0,x1) }),
      _414: x0 => new MutationObserver(x0),
      _415: () => ({}),
      _416: (x0,x1,x2) => x0.observe(x1,x2),
      _417: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._417(f,arguments.length,x0) }),
      _418: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._418(f,arguments.length,x0) }),
      _419: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._419(f,arguments.length,x0) }),
      _420: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._420(f,arguments.length,x0) }),
      _421: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._421(f,arguments.length,x0) }),
      _422: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._422(f,arguments.length,x0) }),
      _423: (x0,x1) => x0.contains(x1),
      _424: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._424(f,arguments.length,x0) }),
      _425: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._425(f,arguments.length,x0) }),
      _426: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._426(f,arguments.length,x0) }),
      _427: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._427(f,arguments.length,x0) }),
      _428: x0 => x0.getBoundingClientRect(),
      _429: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._429(f,arguments.length,x0) }),
      _430: (x0,x1) => x0.setPointerCapture(x1),
      _431: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._431(f,arguments.length,x0) }),
      _432: (x0,x1) => x0.hasPointerCapture(x1),
      _433: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._433(f,arguments.length,x0) }),
      _434: (x0,x1) => x0.setLineDash(x1),
      _435: (x0,x1,x2) => x0.translate(x1,x2),
      _436: (x0,x1) => x0.rotate(x1),
      _437: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
      _438: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._438(f,arguments.length,x0) }),
      _439: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._439(f,arguments.length,x0) }),
      _440: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._440(f,arguments.length,x0) }),
      _441: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._441(f,arguments.length,x0) }),
      _442: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._442(f,arguments.length,x0) }),
      _443: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._443(f,arguments.length,x0) }),
      _444: (x0,x1) => x0.alert(x1),
      _445: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._445(f,arguments.length,x0) }),
      _446: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _447: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._447(f,arguments.length,x0) }),
      _448: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._448(f,arguments.length,x0) }),
      _449: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._449(f,arguments.length,x0) }),
      _450: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._450(f,arguments.length,x0) }),
      _451: (module,f) => finalizeWrapper(f, function() { return module.exports._451(f,arguments.length) }),
      _452: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _453: (module,f) => finalizeWrapper(f, function() { return module.exports._453(f,arguments.length) }),
      _454: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._454(f,arguments.length,x0) }),
      _455: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._455(f,arguments.length,x0) }),
      _456: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._456(f,arguments.length,x0) }),
      _457: x0 => x0.hasChildNodes(),
      _458: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._458(f,arguments.length,x0) }),
      _459: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._459(f,arguments.length,x0) }),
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
      _472: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._472(f,arguments.length,x0) }),
      _473: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._473(f,arguments.length,x0) }),
      _474: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._474(f,arguments.length,x0) }),
      _475: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._475(f,arguments.length,x0) }),
      _476: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._476(f,arguments.length,x0) }),
      _477: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._477(f,arguments.length,x0) }),
      _478: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._478(f,arguments.length,x0) }),
      _479: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._479(f,arguments.length,x0) }),
      _480: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._480(f,arguments.length,x0) }),
      _481: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._481(f,arguments.length,x0) }),
      _482: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._482(f,arguments.length,x0) }),
      _483: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._483(f,arguments.length,x0) }),
      _484: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._484(f,arguments.length,x0) }),
      _485: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._485(f,arguments.length,x0) }),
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
      _497: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._497(f,arguments.length,x0) }),
      _498: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._498(f,arguments.length,x0) }),
      _499: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._499(f,arguments.length,x0) }),
      _500: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._500(f,arguments.length,x0) }),
      _501: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
      _502: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._502(f,arguments.length,x0) }),
      _503: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._503(f,arguments.length,x0) }),
      _504: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._504(f,arguments.length,x0) }),
      _505: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._505(f,arguments.length,x0) }),
      _506: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._506(f,arguments.length,x0) }),
      _507: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._507(f,arguments.length,x0) }),
      _508: (x0,x1,x2) => x0.scale(x1,x2),
      _509: (x0,x1) => x0.getComputedStyle(x1),
      _510: (x0,x1) => x0.getPropertyValue(x1),
      _511: x0 => x0.play(),
      _512: x0 => x0.pause(),
      _513: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._513(f,arguments.length,x0) }),
      _514: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._514(f,arguments.length,x0) }),
      _515: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._515(f,arguments.length,x0) }),
      _516: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._516(f,arguments.length,x0) }),
      _517: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._517(f,arguments.length,x0) }),
      _518: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._518(f,arguments.length,x0) }),
      _519: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._519(f,arguments.length,x0) }),
      _520: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._520(f,arguments.length,x0) }),
      _521: (x0,x1) => x0.namedItem(x1),
      _522: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._522(f,arguments.length,x0) }),
      _523: (x0,x1,x2) => x0.removeEventListener(x1,x2),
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
      _534: (x0,x1) => x0.removeProperty(x1),
      _535: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._535(f,arguments.length,x0) }),
      _536: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._536(f,arguments.length,x0) }),
      _537: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._537(f,arguments.length,x0) }),
      _538: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._538(f,arguments.length,x0) }),
      _539: x0 => x0.scrollIntoView(),
      _540: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._540(f,arguments.length,x0) }),
      _541: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._541(f,arguments.length,x0) }),
      _542: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._542(f,arguments.length,x0) }),
      _543: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._543(f,arguments.length,x0) }),
      _544: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._544(f,arguments.length,x0) }),
      _545: x0 => ({once: x0}),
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
      _558: x0 => new CustomEvent(x0),
      _559: (x0,x1) => x0.dispatchEvent(x1),
      _560: (x0,x1,x2) => x0.open(x1,x2),
      _561: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._561(f,arguments.length,x0) }),
      _562: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._562(f,arguments.length,x0) }),
      _563: () => new FormData(),
      _564: (x0,x1,x2) => x0.append(x1,x2),
      _565: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._565(f,arguments.length,x0) }),
      _566: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._566(f,arguments.length,x0) }),
      _569: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._569(f,arguments.length,x0) }),
      _570: o => o instanceof Array,
      _580: a => a.length,
      _582: (a, i) => a[i],
      _585: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _588: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _589: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _590: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _591: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _592: o => o instanceof Uint8ClampedArray,
      _593: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _594: o => o instanceof Uint16Array,
      _595: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _596: o => o instanceof Int16Array,
      _597: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _598: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _599: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _600: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _601: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _604: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _605: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _606: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _607: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _608: (a, i) => a.push(i),
      _609: (t, s) => t.set(s),
      _611: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _613: o => o.buffer,
      _614: o => o.byteOffset,
      _615: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _616: (b, o) => new DataView(b, o),
      _617: (b, o, l) => new DataView(b, o, l),
      _618: Function.prototype.call.bind(DataView.prototype.getUint8),
      _619: Function.prototype.call.bind(DataView.prototype.setUint8),
      _620: Function.prototype.call.bind(DataView.prototype.getInt8),
      _621: Function.prototype.call.bind(DataView.prototype.setInt8),
      _622: Function.prototype.call.bind(DataView.prototype.getUint16),
      _623: Function.prototype.call.bind(DataView.prototype.setUint16),
      _624: Function.prototype.call.bind(DataView.prototype.getInt16),
      _625: Function.prototype.call.bind(DataView.prototype.setInt16),
      _626: Function.prototype.call.bind(DataView.prototype.getUint32),
      _627: Function.prototype.call.bind(DataView.prototype.setUint32),
      _628: Function.prototype.call.bind(DataView.prototype.getInt32),
      _629: Function.prototype.call.bind(DataView.prototype.setInt32),
      _634: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _635: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _636: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _637: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _638: Function.prototype.call.bind(Number.prototype.toString),
      _639: Function.prototype.call.bind(BigInt.prototype.toString),
      _640: Function.prototype.call.bind(Number.prototype.toString),
      _641: (d, digits) => d.toFixed(digits),
      _644: (d, precision) => d.toPrecision(precision),
      _679: (x0,x1) => { x0.onerror = x1 },
      _681: (x0,x1) => { x0.onload = x1 },
      _698: x0 => x0.status,
      _703: x0 => x0.responseText,
      _746: (x0,x1) => { x0.title = x1 },
      _767: (x0,x1) => { x0.innerText = x1 },
      _775: x0 => x0.offsetWidth,
      _776: x0 => x0.offsetHeight,
      _777: x0 => x0.style,
      _918: (x0,x1) => { x0.onwheel = x1 },
      _940: (x0,x1) => { x0.onpointerdown = x1 },
      _942: (x0,x1) => { x0.onpointermove = x1 },
      _974: x0 => x0.dataset,
      _980: (x0,x1) => { x0.tabIndex = x1 },
      _982: (x0,x1,x2) => { x0[x1] = x2 },
      _1030: x0 => x0.content,
      _1134: (x0,x1) => { x0.target = x1 },
      _1136: (x0,x1) => { x0.download = x1 },
      _1140: (x0,x1) => { x0.rel = x1 },
      _1161: (x0,x1) => { x0.href = x1 },
      _1207: (x0,x1) => { x0.alt = x1 },
      _1209: (x0,x1) => { x0.src = x1 },
      _1233: (x0,x1) => { x0.loading = x1 },
      _1254: (x0,x1) => { x0.src = x1 },
      _1261: (x0,x1) => { x0.allow = x1 },
      _1383: (x0,x1) => { x0.src = x1 },
      _1391: (x0,x1) => { x0.preload = x1 },
      _1395: x0 => x0.currentTime,
      _1396: (x0,x1) => { x0.currentTime = x1 },
      _1397: x0 => x0.duration,
      _1398: x0 => x0.paused,
      _1413: (x0,x1) => { x0.controls = x1 },
      _1687: x0 => x0.elements,
      _1691: (x0,x1) => { x0.htmlFor = x1 },
      _1707: (x0,x1) => { x0.autocomplete = x1 },
      _1710: x0 => x0.checked,
      _1711: (x0,x1) => { x0.checked = x1 },
      _1715: (x0,x1) => { x0.disabled = x1 },
      _1717: x0 => x0.files,
      _1735: (x0,x1) => { x0.max = x1 },
      _1737: (x0,x1) => { x0.maxLength = x1 },
      _1739: (x0,x1) => { x0.min = x1 },
      _1744: x0 => x0.name,
      _1745: (x0,x1) => { x0.name = x1 },
      _1749: (x0,x1) => { x0.placeholder = x1 },
      _1753: (x0,x1) => { x0.required = x1 },
      _1759: (x0,x1) => { x0.step = x1 },
      _1760: x0 => x0.type,
      _1761: (x0,x1) => { x0.type = x1 },
      _1764: x0 => x0.value,
      _1765: (x0,x1) => { x0.value = x1 },
      _1776: x0 => x0.selectionStart,
      _1799: (x0,x1) => { x0.disabled = x1 },
      _1814: (x0,x1) => { x0.type = x1 },
      _1854: x0 => x0.value,
      _1855: (x0,x1) => { x0.value = x1 },
      _1873: (x0,x1) => { x0.selected = x1 },
      _1875: (x0,x1) => { x0.value = x1 },
      _1877: (x0,x1) => { x0.text = x1 },
      _1895: (x0,x1) => { x0.maxLength = x1 },
      _1898: x0 => x0.name,
      _1899: (x0,x1) => { x0.name = x1 },
      _1901: (x0,x1) => { x0.placeholder = x1 },
      _1905: (x0,x1) => { x0.required = x1 },
      _1907: (x0,x1) => { x0.rows = x1 },
      _1913: x0 => x0.value,
      _1914: (x0,x1) => { x0.value = x1 },
      _2000: x0 => x0.open,
      _2036: x0 => x0.content,
      _2056: x0 => x0.width,
      _2057: (x0,x1) => { x0.width = x1 },
      _2058: x0 => x0.height,
      _2059: (x0,x1) => { x0.height = x1 },
      _2105: (x0,x1) => { x0.strokeStyle = x1 },
      _2107: (x0,x1) => { x0.fillStyle = x1 },
      _2119: (x0,x1) => { x0.lineWidth = x1 },
      _2121: (x0,x1) => { x0.lineCap = x1 },
      _2129: (x0,x1) => { x0.font = x1 },
      _2131: (x0,x1) => { x0.textAlign = x1 },
      _2133: (x0,x1) => { x0.textBaseline = x1 },
      _2437: (x0,x1) => { x0.dropEffect = x1 },
      _2439: (x0,x1) => { x0.effectAllowed = x1 },
      _2454: x0 => x0.dataTransfer,
      _2458: () => globalThis.window,
      _2495: x0 => x0.location,
      _2496: x0 => x0.history,
      _2520: x0 => x0.innerWidth,
      _2530: x0 => x0.devicePixelRatio,
      _2773: x0 => x0.performance,
      _2778: x0 => x0.localStorage,
      _2786: (x0,x1) => { x0.href = x1 },
      _2792: x0 => x0.hostname,
      _2796: x0 => x0.pathname,
      _2800: x0 => x0.hash,
      _2952: x0 => x0.data,
      _2999: (x0,x1) => { x0.onmessage = x1 },
      _3324: x0 => x0.readyState,
      _3333: x0 => x0.protocol,
      _3337: (x0,x1) => { x0.binaryType = x1 },
      _3340: x0 => x0.code,
      _3341: x0 => x0.reason,
      _5008: x0 => x0.type,
      _5009: x0 => x0.target,
      _5058: x0 => x0.length,
      _5060: x0 => x0.length,
      _5064: (x0,x1) => { x0.childList = x1 },
      _5070: (x0,x1) => { x0.subtree = x1 },
      _5095: x0 => x0.nodeType,
      _5098: x0 => x0.isConnected,
      _5100: x0 => x0.parentNode,
      _5101: x0 => x0.parentElement,
      _5102: x0 => x0.childNodes,
      _5103: x0 => x0.firstChild,
      _5106: x0 => x0.nextSibling,
      _5110: (x0,x1) => { x0.textContent = x1 },
      _5114: () => globalThis.document,
      _5171: x0 => x0.documentElement,
      _5187: x0 => x0.readyState,
      _5189: (x0,x1) => { x0.title = x1 },
      _5192: x0 => x0.body,
      _5205: x0 => x0.hidden,
      _5235: x0 => x0.activeElement,
      _5516: x0 => x0.tagName,
      _5518: (x0,x1) => { x0.id = x1 },
      _5520: (x0,x1) => { x0.className = x1 },
      _5521: x0 => x0.classList,
      _5527: x0 => x0.scrollTop,
      _5528: (x0,x1) => { x0.scrollTop = x1 },
      _5532: x0 => x0.scrollHeight,
      _5535: x0 => x0.clientWidth,
      _5536: x0 => x0.clientHeight,
      _5541: x0 => x0.innerHTML,
      _5542: (x0,x1) => { x0.innerHTML = x1 },
      _5545: x0 => x0.children,
      _5547: x0 => x0.lastElementChild,
      _5549: x0 => x0.previousElementSibling,
      _5847: x0 => x0.clientX,
      _5848: x0 => x0.clientY,
      _5914: x0 => x0.deltaY,
      _5946: x0 => x0.key,
      _5947: x0 => x0.code,
      _6082: x0 => x0.pointerId,
      _6107: (x0,x1,x2) => x0.createElementNS(x1,x2),
      _6308: x0 => x0.style,
      _7059: x0 => x0.length,
      _7567: x0 => x0.ok,
      _9585: (x0,x1) => { x0.cssText = x1 },
      _9593: (x0,x1) => { x0.alignItems = x1 },
      _9639: (x0,x1) => { x0.backfaceVisibility = x1 },
      _9641: (x0,x1) => { x0.background = x1 },
      _9649: (x0,x1) => { x0.backgroundColor = x1 },
      _9651: (x0,x1) => { x0.backgroundImage = x1 },
      _9655: (x0,x1) => { x0.backgroundPosition = x1 },
      _9667: (x0,x1) => { x0.backgroundSize = x1 },
      _9695: (x0,x1) => { x0.border = x1 },
      _9725: (x0,x1) => { x0.borderBottom = x1 },
      _9811: (x0,x1) => { x0.borderRadius = x1 },
      _9847: (x0,x1) => { x0.bottom = x1 },
      _9851: (x0,x1) => { x0.boxShadow = x1 },
      _9863: (x0,x1) => { x0.boxSizing = x1 },
      _9891: (x0,x1) => { x0.color = x1 },
      _9963: (x0,x1) => { x0.cursor = x1 },
      _9972: x0 => x0.display,
      _9973: (x0,x1) => { x0.display = x1 },
      _10005: (x0,x1) => { x0.flex = x1 },
      _10009: (x0,x1) => { x0.flexDirection = x1 },
      _10013: (x0,x1) => { x0.flexGrow = x1 },
      _10017: (x0,x1) => { x0.flexWrap = x1 },
      _10037: (x0,x1) => { x0.fontFamily = x1 },
      _10049: (x0,x1) => { x0.fontSize = x1 },
      _10085: (x0,x1) => { x0.fontWeight = x1 },
      _10095: (x0,x1) => { x0.gap = x1 },
      _10131: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10136: x0 => x0.height,
      _10137: (x0,x1) => { x0.height = x1 },
      _10169: (x0,x1) => { x0.inset = x1 },
      _10187: (x0,x1) => { x0.justifyContent = x1 },
      _10193: (x0,x1) => { x0.left = x1 },
      _10195: (x0,x1) => { x0.letterSpacing = x1 },
      _10205: (x0,x1) => { x0.lineHeight = x1 },
      _10215: (x0,x1) => { x0.listStyle = x1 },
      _10223: (x0,x1) => { x0.margin = x1 },
      _10231: (x0,x1) => { x0.marginBottom = x1 },
      _10241: (x0,x1) => { x0.marginLeft = x1 },
      _10245: (x0,x1) => { x0.marginTop = x1 },
      _10309: (x0,x1) => { x0.maxWidth = x1 },
      _10313: (x0,x1) => { x0.minHeight = x1 },
      _10319: (x0,x1) => { x0.minWidth = x1 },
      _10331: (x0,x1) => { x0.objectFit = x1 },
      _10349: (x0,x1) => { x0.opacity = x1 },
      _10355: (x0,x1) => { x0.outline = x1 },
      _10365: (x0,x1) => { x0.overflow = x1 },
      _10399: (x0,x1) => { x0.overflowY = x1 },
      _10413: (x0,x1) => { x0.padding = x1 },
      _10421: (x0,x1) => { x0.paddingBottom = x1 },
      _10433: (x0,x1) => { x0.paddingTop = x1 },
      _10451: (x0,x1) => { x0.perspective = x1 },
      _10453: (x0,x1) => { x0.perspectiveOrigin = x1 },
      _10461: (x0,x1) => { x0.pointerEvents = x1 },
      _10463: (x0,x1) => { x0.position = x1 },
      _10493: (x0,x1) => { x0.right = x1 },
      _10673: (x0,x1) => { x0.textAlign = x1 },
      _10689: (x0,x1) => { x0.textDecoration = x1 },
      _10755: (x0,x1) => { x0.top = x1 },
      _10759: (x0,x1) => { x0.transform = x1 },
      _10763: (x0,x1) => { x0.transformOrigin = x1 },
      _10765: (x0,x1) => { x0.transformStyle = x1 },
      _10767: (x0,x1) => { x0.transition = x1 },
      _10783: (x0,x1) => { x0.userSelect = x1 },
      _10819: (x0,x1) => { x0.whiteSpace = x1 },
      _10827: (x0,x1) => { x0.width = x1 },
      _10855: (x0,x1) => { x0.zIndex = x1 },
      _11195: x0 => x0.name,
      _11530: x0 => x0.top,
      _11533: x0 => x0.left,
      _11540: x0 => x0.width,
      _11542: x0 => x0.height,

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
