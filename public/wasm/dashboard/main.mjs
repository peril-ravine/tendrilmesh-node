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
      _270: (x0,x1) => x0.append(x1),
      _271: (x0,x1) => x0.appendChild(x1),
      _272: (x0,x1) => x0.add(x1),
      _273: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._273(f,arguments.length,x0) }),
      _274: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _275: (x0,x1) => x0.querySelectorAll(x1),
      _276: (x0,x1) => x0.item(x1),
      _277: x0 => x0.remove(),
      _278: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._278(f,arguments.length,x0) }),
      _279: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._279(f,arguments.length,x0) }),
      _280: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._280(f,arguments.length,x0) }),
      _281: (x0,x1) => x0.confirm(x1),
      _282: (x0,x1,x2) => x0.setData(x1,x2),
      _283: (x0,x1) => x0.getData(x1),
      _284: (x0,x1) => x0.getItem(x1),
      _285: (x0,x1,x2) => x0.setItem(x1,x2),
      _286: (x0,x1) => x0.createTextNode(x1),
      _287: (x0,x1) => x0.getContext(x1),
      _288: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _289: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _290: x0 => x0.beginPath(),
      _291: (x0,x1,x2) => x0.moveTo(x1,x2),
      _292: (x0,x1,x2) => x0.lineTo(x1,x2),
      _293: x0 => x0.closePath(),
      _294: x0 => x0.fill(),
      _295: x0 => x0.stroke(),
      _296: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _297: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _298: x0 => x0.reset(),
      _299: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._299(f,arguments.length,x0) }),
      _300: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._300(f,arguments.length,x0) }),
      _301: (x0,x1) => x0.getAttribute(x1),
      _302: (x0,x1) => x0.contains(x1),
      _303: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._303(f,arguments.length,x0) }),
      _304: (x0,x1) => x0.item(x1),
      _305: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._305(f,arguments.length,x0) }),
      _306: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _307: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._307(f,arguments.length,x0) }),
      _308: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._308(f,arguments.length,x0) }),
      _309: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._309(f,arguments.length,x0) }),
      _310: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._310(f,arguments.length,x0) }),
      _311: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._311(f,arguments.length,x0) }),
      _312: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._312(f,arguments.length,x0) }),
      _313: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._313(f,arguments.length,x0) }),
      _314: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._314(f,arguments.length,x0) }),
      _315: (x0,x1) => x0.namedItem(x1),
      _316: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._316(f,arguments.length,x0) }),
      _317: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._317(f,arguments.length,x0) }),
      _318: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._318(f,arguments.length,x0) }),
      _319: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._319(f,arguments.length,x0) }),
      _320: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._320(f,arguments.length,x0) }),
      _321: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._321(f,arguments.length,x0) }),
      _322: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._322(f,arguments.length,x0) }),
      _323: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._323(f,arguments.length,x0) }),
      _324: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._324(f,arguments.length,x0) }),
      _325: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._325(f,arguments.length,x0) }),
      _326: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._326(f,arguments.length,x0) }),
      _327: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._327(f,arguments.length,x0) }),
      _328: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._328(f,arguments.length,x0) }),
      _329: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._329(f,arguments.length,x0) }),
      _330: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._330(f,arguments.length,x0) }),
      _331: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._331(f,arguments.length,x0) }),
      _332: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._332(f,arguments.length,x0) }),
      _333: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._333(f,arguments.length,x0) }),
      _334: x0 => new MessageEvent(x0),
      _335: (x0,x1) => x0.dispatchEvent(x1),
      _336: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._336(f,arguments.length,x0) }),
      _337: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._337(f,arguments.length,x0) }),
      _338: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._338(f,arguments.length,x0) }),
      _339: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._339(f,arguments.length,x0) }),
      _340: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._340(f,arguments.length,x0) }),
      _341: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._341(f,arguments.length,x0) }),
      _342: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._342(f,arguments.length,x0) }),
      _343: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._343(f,arguments.length,x0) }),
      _344: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._344(f,arguments.length,x0) }),
      _345: (x0,x1,x2) => x0.prompt(x1,x2),
      _346: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._346(f,arguments.length,x0) }),
      _347: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._347(f,arguments.length,x0) }),
      _348: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._348(f,arguments.length,x0) }),
      _349: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._349(f,arguments.length,x0) }),
      _350: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._350(f,arguments.length,x0) }),
      _351: (x0,x1) => x0.alert(x1),
      _352: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._352(f,arguments.length,x0) }),
      _353: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._353(f,arguments.length,x0) }),
      _354: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._354(f,arguments.length,x0) }),
      _355: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._355(f,arguments.length,x0) }),
      _356: (x0,x1) => x0.item(x1),
      _357: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._357(f,arguments.length,x0) }),
      _358: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._358(f,arguments.length,x0) }),
      _359: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._359(f,arguments.length,x0) }),
      _360: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._360(f,arguments.length,x0) }),
      _361: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._361(f,arguments.length,x0) }),
      _362: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._362(f,arguments.length,x0) }),
      _363: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._363(f,arguments.length,x0) }),
      _364: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._364(f,arguments.length,x0) }),
      _365: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._365(f,arguments.length,x0) }),
      _366: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._366(f,arguments.length,x0) }),
      _367: (x0,x1) => x0.getElementById(x1),
      _368: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._368(f,arguments.length,x0) }),
      _369: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._369(f,arguments.length,x0) }),
      _370: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._370(f,arguments.length,x0) }),
      _371: x0 => x0.click(),
      _372: (x0,x1) => x0.removeChild(x1),
      _373: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._373(f,arguments.length,x0) }),
      _374: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._374(f,arguments.length,x0) }),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._378(f,arguments.length,x0) }),
      _379: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._379(f,arguments.length,x0) }),
      _380: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._380(f,arguments.length,x0) }),
      _381: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._381(f,arguments.length,x0) }),
      _382: (x0,x1) => x0.prompt(x1),
      _383: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._383(f,arguments.length,x0) }),
      _384: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._384(f,arguments.length,x0) }),
      _385: x0 => new BroadcastChannel(x0),
      _386: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._386(f,arguments.length,x0) }),
      _387: (x0,x1) => x0.postMessage(x1),
      _388: x0 => x0.close(),
      _389: (x0,x1) => x0.querySelectorAll(x1),
      _390: (x0,x1,x2) => x0.setProperty(x1,x2),
      _391: (x0,x1) => x0.querySelector(x1),
      _392: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _393: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._393(f,arguments.length,x0) }),
      _394: (x0,x1) => x0.closest(x1),
      _395: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._395(f,arguments.length,x0) }),
      _396: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._396(f,arguments.length,x0) }),
      _397: (x0,x1,x2) => x0.toggle(x1,x2),
      _398: x0 => x0.disconnect(),
      _399: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._399(f,arguments.length,x0,x1) }),
      _400: x0 => new MutationObserver(x0),
      _401: () => ({}),
      _402: (x0,x1,x2) => x0.observe(x1,x2),
      _403: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._403(f,arguments.length,x0) }),
      _404: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._404(f,arguments.length,x0) }),
      _405: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._405(f,arguments.length,x0) }),
      _406: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._406(f,arguments.length,x0) }),
      _407: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._407(f,arguments.length,x0) }),
      _408: x0 => x0.now(),
      _409: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _410: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _411: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _412: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _413: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _414: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _415: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._415(f,arguments.length,x0) }),
      _416: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._416(f,arguments.length,x0) }),
      _417: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._417(f,arguments.length,x0) }),
      _418: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._418(f,arguments.length,x0) }),
      _419: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._419(f,arguments.length,x0) }),
      _420: x0 => x0.save(),
      _421: x0 => x0.clip(),
      _422: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _423: x0 => x0.restore(),
      _424: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _425: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _426: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._426(f,arguments.length,x0) }),
      _427: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._427(f,arguments.length,x0) }),
      _428: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._428(f,arguments.length,x0) }),
      _429: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._429(f,arguments.length,x0) }),
      _430: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._430(f,arguments.length,x0) }),
      _431: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._431(f,arguments.length,x0) }),
      _432: x0 => x0.getBoundingClientRect(),
      _433: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._433(f,arguments.length,x0) }),
      _434: (x0,x1) => x0.setPointerCapture(x1),
      _435: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._435(f,arguments.length,x0) }),
      _436: (x0,x1) => x0.hasPointerCapture(x1),
      _437: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._437(f,arguments.length,x0) }),
      _438: (x0,x1,x2) => x0.translate(x1,x2),
      _439: (x0,x1) => x0.rotate(x1),
      _440: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
      _441: (x0,x1) => x0.setLineDash(x1),
      _442: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._442(f,arguments.length,x0) }),
      _443: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._443(f,arguments.length,x0) }),
      _444: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._444(f,arguments.length,x0) }),
      _445: (x0,x1) => x0.remove(x1),
      _446: (x0,x1) => x0.removeAttribute(x1),
      _447: (x0,x1) => x0.contains(x1),
      _448: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._448(f,arguments.length,x0) }),
      _449: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._449(f,arguments.length,x0) }),
      _450: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._450(f,arguments.length,x0) }),
      _451: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._451(f,arguments.length,x0) }),
      _452: x0 => x0.focus(),
      _453: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _454: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._454(f,arguments.length,x0) }),
      _455: (x0,x1) => x0.hasAttribute(x1),
      _456: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._456(f,arguments.length,x0) }),
      _457: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._457(f,arguments.length,x0) }),
      _458: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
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
      _471: (x0,x1) => x0.requestAnimationFrame(x1),
      _472: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._472(f,arguments.length,x0) }),
      _473: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._473(f,arguments.length,x0) }),
      _475: (module,f) => finalizeWrapper(f, function() { return module.exports._475(f,arguments.length) }),
      _476: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _477: (module,f) => finalizeWrapper(f, function() { return module.exports._477(f,arguments.length) }),
      _478: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._478(f,arguments.length,x0) }),
      _479: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._479(f,arguments.length,x0) }),
      _480: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._480(f,arguments.length,x0) }),
      _481: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._481(f,arguments.length,x0) }),
      _482: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._482(f,arguments.length,x0) }),
      _483: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._483(f,arguments.length,x0) }),
      _484: (x0,x1) => x0.toggle(x1),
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
      _501: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._501(f,arguments.length,x0) }),
      _502: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._502(f,arguments.length,x0) }),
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
      _514: (x0,x1,x2) => x0.scale(x1,x2),
      _515: (x0,x1) => x0.getComputedStyle(x1),
      _516: (x0,x1) => x0.getPropertyValue(x1),
      _517: x0 => x0.play(),
      _518: x0 => x0.pause(),
      _519: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._519(f,arguments.length,x0) }),
      _520: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._520(f,arguments.length,x0) }),
      _521: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._521(f,arguments.length,x0) }),
      _522: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._522(f,arguments.length,x0) }),
      _523: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._523(f,arguments.length,x0) }),
      _524: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._524(f,arguments.length,x0) }),
      _525: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._525(f,arguments.length,x0) }),
      _526: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._526(f,arguments.length,x0) }),
      _527: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._527(f,arguments.length,x0) }),
      _528: (x0,x1,x2) => x0.removeEventListener(x1,x2),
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
      _539: (x0,x1) => x0.removeProperty(x1),
      _540: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._540(f,arguments.length,x0) }),
      _541: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._541(f,arguments.length,x0) }),
      _542: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._542(f,arguments.length,x0) }),
      _543: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._543(f,arguments.length,x0) }),
      _544: x0 => x0.scrollIntoView(),
      _545: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._545(f,arguments.length,x0) }),
      _546: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._546(f,arguments.length,x0) }),
      _547: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._547(f,arguments.length,x0) }),
      _548: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._548(f,arguments.length,x0) }),
      _549: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._549(f,arguments.length,x0) }),
      _550: x0 => ({once: x0}),
      _551: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._551(f,arguments.length,x0) }),
      _552: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._552(f,arguments.length,x0) }),
      _553: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._553(f,arguments.length,x0) }),
      _554: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._554(f,arguments.length,x0) }),
      _555: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._555(f,arguments.length,x0) }),
      _556: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._556(f,arguments.length,x0) }),
      _557: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._557(f,arguments.length,x0) }),
      _558: (x0,x1) => x0.removeItem(x1),
      _559: x0 => new CustomEvent(x0),
      _560: (x0,x1,x2) => x0.open(x1,x2),
      _561: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._561(f,arguments.length,x0) }),
      _562: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._562(f,arguments.length,x0) }),
      _563: () => new FormData(),
      _564: (x0,x1,x2) => x0.append(x1,x2),
      _565: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._565(f,arguments.length,x0) }),
      _566: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._566(f,arguments.length,x0) }),
      _569: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._569(f,arguments.length,x0) }),
      _570: o => o instanceof Array,
      _576: (a, s) => a.join(s),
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
      _761: (x0,x1) => { x0.draggable = x1 },
      _767: (x0,x1) => { x0.innerText = x1 },
      _775: x0 => x0.offsetWidth,
      _776: x0 => x0.offsetHeight,
      _777: x0 => x0.style,
      _918: (x0,x1) => { x0.onwheel = x1 },
      _940: (x0,x1) => { x0.onpointerdown = x1 },
      _942: (x0,x1) => { x0.onpointermove = x1 },
      _974: x0 => x0.dataset,
      _980: (x0,x1) => { x0.tabIndex = x1 },
      _981: (x0,x1) => x0[x1],
      _982: (x0,x1,x2) => { x0[x1] = x2 },
      _1030: x0 => x0.content,
      _1134: (x0,x1) => { x0.target = x1 },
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
      _1633: (x0,x1) => { x0.colSpan = x1 },
      _1687: x0 => x0.elements,
      _1691: (x0,x1) => { x0.htmlFor = x1 },
      _1703: (x0,x1) => { x0.accept = x1 },
      _1710: x0 => x0.checked,
      _1711: (x0,x1) => { x0.checked = x1 },
      _1717: x0 => x0.files,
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
      _2437: (x0,x1) => { x0.dropEffect = x1 },
      _2439: (x0,x1) => { x0.effectAllowed = x1 },
      _2454: x0 => x0.dataTransfer,
      _2458: () => globalThis.window,
      _2497: x0 => x0.location,
      _2498: x0 => x0.history,
      _2522: x0 => x0.innerWidth,
      _2532: x0 => x0.devicePixelRatio,
      _2775: x0 => x0.performance,
      _2780: x0 => x0.localStorage,
      _2789: (x0,x1) => { x0.href = x1 },
      _2795: x0 => x0.hostname,
      _2799: x0 => x0.pathname,
      _2803: x0 => x0.hash,
      _2955: x0 => x0.data,
      _3002: (x0,x1) => { x0.onmessage = x1 },
      _3327: x0 => x0.readyState,
      _3336: x0 => x0.protocol,
      _3340: (x0,x1) => { x0.binaryType = x1 },
      _3343: x0 => x0.code,
      _3344: x0 => x0.reason,
      _5011: x0 => x0.type,
      _5012: x0 => x0.target,
      _5061: x0 => x0.length,
      _5063: x0 => x0.length,
      _5067: (x0,x1) => { x0.childList = x1 },
      _5073: (x0,x1) => { x0.subtree = x1 },
      _5099: x0 => x0.nodeType,
      _5102: x0 => x0.isConnected,
      _5104: x0 => x0.parentNode,
      _5106: x0 => x0.childNodes,
      _5107: x0 => x0.firstChild,
      _5114: (x0,x1) => { x0.textContent = x1 },
      _5118: () => globalThis.document,
      _5175: x0 => x0.documentElement,
      _5191: x0 => x0.readyState,
      _5193: (x0,x1) => { x0.title = x1 },
      _5196: x0 => x0.body,
      _5209: x0 => x0.hidden,
      _5239: x0 => x0.activeElement,
      _5520: x0 => x0.tagName,
      _5522: (x0,x1) => { x0.id = x1 },
      _5524: (x0,x1) => { x0.className = x1 },
      _5525: x0 => x0.classList,
      _5531: x0 => x0.scrollTop,
      _5532: (x0,x1) => { x0.scrollTop = x1 },
      _5536: x0 => x0.scrollHeight,
      _5539: x0 => x0.clientWidth,
      _5540: x0 => x0.clientHeight,
      _5545: x0 => x0.innerHTML,
      _5546: (x0,x1) => { x0.innerHTML = x1 },
      _5549: x0 => x0.children,
      _5551: x0 => x0.lastElementChild,
      _5851: x0 => x0.clientX,
      _5852: x0 => x0.clientY,
      _5918: x0 => x0.deltaY,
      _5950: x0 => x0.key,
      _5951: x0 => x0.code,
      _6086: x0 => x0.pointerId,
      _7063: x0 => x0.length,
      _9590: (x0,x1) => { x0.cssText = x1 },
      _9598: (x0,x1) => { x0.alignItems = x1 },
      _9644: (x0,x1) => { x0.backfaceVisibility = x1 },
      _9646: (x0,x1) => { x0.background = x1 },
      _9654: (x0,x1) => { x0.backgroundColor = x1 },
      _9656: (x0,x1) => { x0.backgroundImage = x1 },
      _9660: (x0,x1) => { x0.backgroundPosition = x1 },
      _9672: (x0,x1) => { x0.backgroundSize = x1 },
      _9700: (x0,x1) => { x0.border = x1 },
      _9730: (x0,x1) => { x0.borderBottom = x1 },
      _9804: (x0,x1) => { x0.borderLeft = x1 },
      _9816: (x0,x1) => { x0.borderRadius = x1 },
      _9818: (x0,x1) => { x0.borderRight = x1 },
      _9836: (x0,x1) => { x0.borderTop = x1 },
      _9852: (x0,x1) => { x0.bottom = x1 },
      _9856: (x0,x1) => { x0.boxShadow = x1 },
      _9868: (x0,x1) => { x0.boxSizing = x1 },
      _9896: (x0,x1) => { x0.color = x1 },
      _9968: (x0,x1) => { x0.cursor = x1 },
      _9977: x0 => x0.display,
      _9978: (x0,x1) => { x0.display = x1 },
      _10010: (x0,x1) => { x0.flex = x1 },
      _10014: (x0,x1) => { x0.flexDirection = x1 },
      _10018: (x0,x1) => { x0.flexGrow = x1 },
      _10022: (x0,x1) => { x0.flexWrap = x1 },
      _10042: (x0,x1) => { x0.fontFamily = x1 },
      _10054: (x0,x1) => { x0.fontSize = x1 },
      _10090: (x0,x1) => { x0.fontWeight = x1 },
      _10100: (x0,x1) => { x0.gap = x1 },
      _10136: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10141: x0 => x0.height,
      _10142: (x0,x1) => { x0.height = x1 },
      _10174: (x0,x1) => { x0.inset = x1 },
      _10192: (x0,x1) => { x0.justifyContent = x1 },
      _10198: (x0,x1) => { x0.left = x1 },
      _10200: (x0,x1) => { x0.letterSpacing = x1 },
      _10210: (x0,x1) => { x0.lineHeight = x1 },
      _10220: (x0,x1) => { x0.listStyle = x1 },
      _10226: (x0,x1) => { x0.listStyleType = x1 },
      _10228: (x0,x1) => { x0.margin = x1 },
      _10236: (x0,x1) => { x0.marginBottom = x1 },
      _10246: (x0,x1) => { x0.marginLeft = x1 },
      _10248: (x0,x1) => { x0.marginRight = x1 },
      _10250: (x0,x1) => { x0.marginTop = x1 },
      _10308: (x0,x1) => { x0.maxHeight = x1 },
      _10314: (x0,x1) => { x0.maxWidth = x1 },
      _10318: (x0,x1) => { x0.minHeight = x1 },
      _10324: (x0,x1) => { x0.minWidth = x1 },
      _10336: (x0,x1) => { x0.objectFit = x1 },
      _10354: (x0,x1) => { x0.opacity = x1 },
      _10370: (x0,x1) => { x0.overflow = x1 },
      _10404: (x0,x1) => { x0.overflowY = x1 },
      _10418: (x0,x1) => { x0.padding = x1 },
      _10426: (x0,x1) => { x0.paddingBottom = x1 },
      _10438: (x0,x1) => { x0.paddingTop = x1 },
      _10456: (x0,x1) => { x0.perspective = x1 },
      _10458: (x0,x1) => { x0.perspectiveOrigin = x1 },
      _10466: (x0,x1) => { x0.pointerEvents = x1 },
      _10468: (x0,x1) => { x0.position = x1 },
      _10498: (x0,x1) => { x0.right = x1 },
      _10678: (x0,x1) => { x0.textAlign = x1 },
      _10694: (x0,x1) => { x0.textDecoration = x1 },
      _10746: (x0,x1) => { x0.textTransform = x1 },
      _10760: (x0,x1) => { x0.top = x1 },
      _10764: (x0,x1) => { x0.transform = x1 },
      _10768: (x0,x1) => { x0.transformOrigin = x1 },
      _10770: (x0,x1) => { x0.transformStyle = x1 },
      _10772: (x0,x1) => { x0.transition = x1 },
      _10788: (x0,x1) => { x0.userSelect = x1 },
      _10824: (x0,x1) => { x0.whiteSpace = x1 },
      _10832: (x0,x1) => { x0.width = x1 },
      _10860: (x0,x1) => { x0.zIndex = x1 },
      _11537: x0 => x0.top,
      _11540: x0 => x0.left,
      _11547: x0 => x0.width,
      _11549: x0 => x0.height,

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
