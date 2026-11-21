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
      _270: (x0,x1) => x0.appendChild(x1),
      _271: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._271(f,arguments.length,x0) }),
      _272: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _273: (x0,x1) => x0.append(x1),
      _274: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._274(f,arguments.length,x0) }),
      _275: (x0,x1) => x0.add(x1),
      _276: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._276(f,arguments.length,x0) }),
      _277: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._277(f,arguments.length,x0) }),
      _278: (x0,x1) => x0.closest(x1),
      _279: (x0,x1) => x0.querySelector(x1),
      _280: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._280(f,arguments.length,x0) }),
      _281: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._281(f,arguments.length,x0) }),
      _282: (x0,x1) => x0.removeAttribute(x1),
      _283: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._283(f,arguments.length,x0) }),
      _284: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._284(f,arguments.length,x0) }),
      _285: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._285(f,arguments.length,x0) }),
      _286: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._286(f,arguments.length,x0) }),
      _287: (x0,x1) => x0.querySelectorAll(x1),
      _288: (x0,x1) => x0.item(x1),
      _289: (x0,x1) => x0.getAttribute(x1),
      _290: (x0,x1,x2) => x0.toggle(x1,x2),
      _291: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _292: (x0,x1) => x0.hasAttribute(x1),
      _293: (x0,x1,x2) => x0.prompt(x1,x2),
      _294: (x0,x1) => x0.item(x1),
      _295: (x0,x1) => ({method: x0,headers: x1}),
      _296: (x0,x1,x2) => x0.fetch(x1,x2),
      _297: x0 => x0.blob(),
      _298: x0 => globalThis.URL.createObjectURL(x0),
      _299: x0 => x0.click(),
      _300: x0 => x0.remove(),
      _301: x0 => globalThis.URL.revokeObjectURL(x0),
      _302: (x0,x1) => x0.confirm(x1),
      _303: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._303(f,arguments.length,x0) }),
      _304: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._304(f,arguments.length,x0) }),
      _305: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._305(f,arguments.length,x0) }),
      _306: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._306(f,arguments.length,x0) }),
      _307: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._307(f,arguments.length,x0) }),
      _308: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._308(f,arguments.length,x0) }),
      _309: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._309(f,arguments.length,x0) }),
      _310: (x0,x1,x2) => x0.setData(x1,x2),
      _311: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._311(f,arguments.length,x0) }),
      _312: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._312(f,arguments.length,x0) }),
      _313: (x0,x1) => x0.getData(x1),
      _314: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._314(f,arguments.length,x0) }),
      _315: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._315(f,arguments.length,x0) }),
      _316: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._316(f,arguments.length,x0) }),
      _317: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._317(f,arguments.length,x0) }),
      _318: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._318(f,arguments.length,x0) }),
      _319: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._319(f,arguments.length,x0) }),
      _323: (x0,x1) => x0.dispatchEvent(x1),
      _324: x0 => new BroadcastChannel(x0),
      _325: (x0,x1) => x0.getElementById(x1),
      _326: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _327: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._327(f,arguments.length,x0) }),
      _328: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._328(f,arguments.length,x0) }),
      _329: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._329(f,arguments.length,x0) }),
      _330: (x0,x1) => x0.getItem(x1),
      _331: (x0,x1,x2) => x0.setItem(x1,x2),
      _332: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._332(f,arguments.length,x0) }),
      _333: (x0,x1) => x0.getContext(x1),
      _334: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _335: x0 => x0.beginPath(),
      _336: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _337: x0 => x0.fill(),
      _338: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _339: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _340: x0 => x0.stroke(),
      _341: (x0,x1) => x0.createTextNode(x1),
      _342: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _343: (x0,x1,x2) => x0.moveTo(x1,x2),
      _344: (x0,x1,x2) => x0.lineTo(x1,x2),
      _345: x0 => x0.closePath(),
      _346: (x0,x1) => x0.item(x1),
      _347: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._347(f,arguments.length,x0) }),
      _348: x0 => x0.reset(),
      _349: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._349(f,arguments.length,x0) }),
      _350: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._350(f,arguments.length,x0) }),
      _351: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._351(f,arguments.length,x0) }),
      _352: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._352(f,arguments.length,x0) }),
      _353: x0 => x0.focus(),
      _354: (x0,x1) => x0.contains(x1),
      _355: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _356: (x0,x1) => x0.prompt(x1),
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
      _367: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._367(f,arguments.length,x0) }),
      _368: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._368(f,arguments.length,x0) }),
      _369: (x0,x1) => x0.removeItem(x1),
      _370: (x0,x1,x2) => x0.open(x1,x2),
      _371: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._371(f,arguments.length,x0) }),
      _372: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._372(f,arguments.length,x0) }),
      _373: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._373(f,arguments.length,x0) }),
      _374: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._374(f,arguments.length,x0) }),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._378(f,arguments.length,x0) }),
      _379: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._379(f,arguments.length,x0) }),
      _380: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._380(f,arguments.length,x0) }),
      _381: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._381(f,arguments.length,x0) }),
      _382: (x0,x1) => x0.removeChild(x1),
      _383: (x0,x1) => x0.postMessage(x1),
      _384: x0 => x0.close(),
      _385: (x0,x1) => x0.querySelectorAll(x1),
      _386: (x0,x1,x2) => x0.setProperty(x1,x2),
      _387: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._387(f,arguments.length,x0) }),
      _388: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._388(f,arguments.length,x0) }),
      _389: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._389(f,arguments.length,x0) }),
      _390: (x0,x1) => x0.remove(x1),
      _391: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._391(f,arguments.length,x0) }),
      _392: x0 => x0.disconnect(),
      _393: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._393(f,arguments.length,x0,x1) }),
      _394: x0 => new MutationObserver(x0),
      _395: () => ({}),
      _396: (x0,x1,x2) => x0.observe(x1,x2),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._398(f,arguments.length,x0) }),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._401(f,arguments.length,x0) }),
      _402: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._402(f,arguments.length,x0) }),
      _403: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._403(f,arguments.length,x0) }),
      _404: (x0,x1,x2) => x0.removeEventListener(x1,x2),
      _405: x0 => x0.now(),
      _406: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _407: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _408: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _409: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _410: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _411: (x0,x1) => x0.measureText(x1),
      _412: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _413: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._413(f,arguments.length,x0) }),
      _414: (x0,x1) => x0.requestAnimationFrame(x1),
      _415: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._415(f,arguments.length,x0) }),
      _416: (x0,x1) => x0.cancelAnimationFrame(x1),
      _417: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._417(f,arguments.length,x0) }),
      _418: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._418(f,arguments.length,x0) }),
      _419: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._419(f,arguments.length,x0) }),
      _420: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._420(f,arguments.length,x0) }),
      _421: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._421(f,arguments.length,x0) }),
      _422: (x0,x1) => x0.toggle(x1),
      _423: x0 => x0.save(),
      _424: x0 => x0.clip(),
      _425: x0 => x0.restore(),
      _426: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _427: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._427(f,arguments.length,x0) }),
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
      _439: (x0,x1) => x0.contains(x1),
      _440: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._440(f,arguments.length,x0) }),
      _441: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._441(f,arguments.length,x0) }),
      _442: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._442(f,arguments.length,x0) }),
      _443: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._443(f,arguments.length,x0) }),
      _444: x0 => x0.getBoundingClientRect(),
      _445: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._445(f,arguments.length,x0) }),
      _446: (x0,x1) => x0.setPointerCapture(x1),
      _447: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._447(f,arguments.length,x0) }),
      _448: (x0,x1) => x0.hasPointerCapture(x1),
      _449: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._449(f,arguments.length,x0) }),
      _450: (x0,x1) => x0.setLineDash(x1),
      _451: (x0,x1,x2) => x0.translate(x1,x2),
      _452: (x0,x1) => x0.rotate(x1),
      _453: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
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
      _464: (x0,x1) => x0.alert(x1),
      _465: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._465(f,arguments.length,x0) }),
      _466: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _467: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._467(f,arguments.length,x0) }),
      _468: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._468(f,arguments.length,x0) }),
      _469: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._469(f,arguments.length,x0) }),
      _470: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._470(f,arguments.length,x0) }),
      _471: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._471(f,arguments.length,x0) }),
      _472: (module,f) => finalizeWrapper(f, function() { return module.exports._472(f,arguments.length) }),
      _473: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _474: (module,f) => finalizeWrapper(f, function() { return module.exports._474(f,arguments.length) }),
      _475: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._475(f,arguments.length,x0) }),
      _476: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._476(f,arguments.length,x0) }),
      _477: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._477(f,arguments.length,x0) }),
      _478: x0 => x0.hasChildNodes(),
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
      _537: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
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
      _549: (x0,x1) => x0.item(x1),
      _550: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._550(f,arguments.length,x0) }),
      _551: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._551(f,arguments.length,x0) }),
      _552: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._552(f,arguments.length,x0) }),
      _553: x0 => x0.load(),
      _554: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._554(f,arguments.length,x0) }),
      _555: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._555(f,arguments.length,x0) }),
      _556: (x0,x1,x2) => x0.createElementNS(x1,x2),
      _557: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._557(f,arguments.length,x0) }),
      _558: x0 => x0.reload(),
      _559: x0 => x0.print(),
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
      _574: (x0,x1,x2) => x0.scale(x1,x2),
      _575: (x0,x1) => x0.getComputedStyle(x1),
      _576: (x0,x1) => x0.getPropertyValue(x1),
      _577: x0 => x0.play(),
      _578: x0 => x0.pause(),
      _579: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._579(f,arguments.length,x0) }),
      _580: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._580(f,arguments.length,x0) }),
      _581: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._581(f,arguments.length,x0) }),
      _582: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._582(f,arguments.length,x0) }),
      _583: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._583(f,arguments.length,x0) }),
      _584: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._584(f,arguments.length,x0) }),
      _585: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._585(f,arguments.length,x0) }),
      _586: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._586(f,arguments.length,x0) }),
      _587: (x0,x1) => x0.namedItem(x1),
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
      _600: (x0,x1) => x0.removeProperty(x1),
      _601: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._601(f,arguments.length,x0) }),
      _602: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._602(f,arguments.length,x0) }),
      _603: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._603(f,arguments.length,x0) }),
      _604: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._604(f,arguments.length,x0) }),
      _605: x0 => x0.scrollIntoView(),
      _606: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._606(f,arguments.length,x0) }),
      _607: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._607(f,arguments.length,x0) }),
      _608: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._608(f,arguments.length,x0) }),
      _609: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._609(f,arguments.length,x0) }),
      _610: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._610(f,arguments.length,x0) }),
      _611: x0 => ({once: x0}),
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
      _624: x0 => new CustomEvent(x0),
      _625: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._625(f,arguments.length,x0) }),
      _626: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._626(f,arguments.length,x0) }),
      _627: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._627(f,arguments.length,x0) }),
      _628: () => new FormData(),
      _629: (x0,x1,x2) => x0.append(x1,x2),
      _630: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._630(f,arguments.length,x0) }),
      _631: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._631(f,arguments.length,x0) }),
      _632: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._632(f,arguments.length,x0) }),
      _636: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._636(f,arguments.length,x0) }),
      _637: o => o instanceof Array,
      _646: (a, b) => a == b ? 0 : (a > b ? 1 : -1),
      _647: a => a.length,
      _649: (a, i) => a[i],
      _650: (a, i, v) => a[i] = v,
      _652: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _655: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _656: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _657: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _658: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _659: o => o instanceof Uint8ClampedArray,
      _660: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _661: o => o instanceof Uint16Array,
      _662: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _663: o => o instanceof Int16Array,
      _664: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _665: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _666: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _667: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _668: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _671: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _672: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _673: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _674: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _675: (a, i) => a.push(i),
      _676: (t, s) => t.set(s),
      _678: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _680: o => o.buffer,
      _681: o => o.byteOffset,
      _682: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _683: (b, o) => new DataView(b, o),
      _684: (b, o, l) => new DataView(b, o, l),
      _685: Function.prototype.call.bind(DataView.prototype.getUint8),
      _686: Function.prototype.call.bind(DataView.prototype.setUint8),
      _687: Function.prototype.call.bind(DataView.prototype.getInt8),
      _688: Function.prototype.call.bind(DataView.prototype.setInt8),
      _689: Function.prototype.call.bind(DataView.prototype.getUint16),
      _690: Function.prototype.call.bind(DataView.prototype.setUint16),
      _691: Function.prototype.call.bind(DataView.prototype.getInt16),
      _692: Function.prototype.call.bind(DataView.prototype.setInt16),
      _693: Function.prototype.call.bind(DataView.prototype.getUint32),
      _694: Function.prototype.call.bind(DataView.prototype.setUint32),
      _695: Function.prototype.call.bind(DataView.prototype.getInt32),
      _696: Function.prototype.call.bind(DataView.prototype.setInt32),
      _701: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _702: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _703: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _704: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _705: Function.prototype.call.bind(Number.prototype.toString),
      _706: Function.prototype.call.bind(BigInt.prototype.toString),
      _707: Function.prototype.call.bind(Number.prototype.toString),
      _708: (d, digits) => d.toFixed(digits),
      _711: (d, precision) => d.toPrecision(precision),
      _746: (x0,x1) => { x0.onerror = x1 },
      _748: (x0,x1) => { x0.onload = x1 },
      _750: (x0,x1) => { x0.ontimeout = x1 },
      _760: (x0,x1) => { x0.timeout = x1 },
      _765: x0 => x0.status,
      _770: x0 => x0.responseText,
      _813: (x0,x1) => { x0.title = x1 },
      _834: (x0,x1) => { x0.innerText = x1 },
      _842: x0 => x0.offsetWidth,
      _843: x0 => x0.offsetHeight,
      _844: x0 => x0.style,
      _985: (x0,x1) => { x0.onwheel = x1 },
      _1007: (x0,x1) => { x0.onpointerdown = x1 },
      _1009: (x0,x1) => { x0.onpointermove = x1 },
      _1041: x0 => x0.dataset,
      _1047: (x0,x1) => { x0.tabIndex = x1 },
      _1049: (x0,x1,x2) => { x0[x1] = x2 },
      _1097: x0 => x0.content,
      _1201: (x0,x1) => { x0.target = x1 },
      _1203: (x0,x1) => { x0.download = x1 },
      _1207: (x0,x1) => { x0.rel = x1 },
      _1228: (x0,x1) => { x0.href = x1 },
      _1259: (x0,x1) => { x0.src = x1 },
      _1274: (x0,x1) => { x0.alt = x1 },
      _1276: (x0,x1) => { x0.src = x1 },
      _1300: (x0,x1) => { x0.loading = x1 },
      _1321: (x0,x1) => { x0.src = x1 },
      _1328: (x0,x1) => { x0.allow = x1 },
      _1449: (x0,x1) => { x0.src = x1 },
      _1457: (x0,x1) => { x0.preload = x1 },
      _1461: x0 => x0.currentTime,
      _1462: (x0,x1) => { x0.currentTime = x1 },
      _1463: x0 => x0.duration,
      _1464: x0 => x0.paused,
      _1475: (x0,x1) => { x0.autoplay = x1 },
      _1479: (x0,x1) => { x0.controls = x1 },
      _1483: (x0,x1) => { x0.muted = x1 },
      _1753: x0 => x0.elements,
      _1757: (x0,x1) => { x0.htmlFor = x1 },
      _1773: (x0,x1) => { x0.autocomplete = x1 },
      _1776: x0 => x0.checked,
      _1777: (x0,x1) => { x0.checked = x1 },
      _1781: (x0,x1) => { x0.disabled = x1 },
      _1783: x0 => x0.files,
      _1801: (x0,x1) => { x0.max = x1 },
      _1803: (x0,x1) => { x0.maxLength = x1 },
      _1805: (x0,x1) => { x0.min = x1 },
      _1810: x0 => x0.name,
      _1811: (x0,x1) => { x0.name = x1 },
      _1815: (x0,x1) => { x0.placeholder = x1 },
      _1819: (x0,x1) => { x0.required = x1 },
      _1825: (x0,x1) => { x0.step = x1 },
      _1826: x0 => x0.type,
      _1827: (x0,x1) => { x0.type = x1 },
      _1830: x0 => x0.value,
      _1831: (x0,x1) => { x0.value = x1 },
      _1842: x0 => x0.selectionStart,
      _1865: (x0,x1) => { x0.disabled = x1 },
      _1880: (x0,x1) => { x0.type = x1 },
      _1920: x0 => x0.value,
      _1921: (x0,x1) => { x0.value = x1 },
      _1939: (x0,x1) => { x0.selected = x1 },
      _1941: (x0,x1) => { x0.value = x1 },
      _1943: (x0,x1) => { x0.text = x1 },
      _1961: (x0,x1) => { x0.maxLength = x1 },
      _1964: x0 => x0.name,
      _1965: (x0,x1) => { x0.name = x1 },
      _1967: (x0,x1) => { x0.placeholder = x1 },
      _1971: (x0,x1) => { x0.required = x1 },
      _1973: (x0,x1) => { x0.rows = x1 },
      _1979: x0 => x0.value,
      _1980: (x0,x1) => { x0.value = x1 },
      _2066: x0 => x0.open,
      _2102: x0 => x0.content,
      _2122: x0 => x0.width,
      _2123: (x0,x1) => { x0.width = x1 },
      _2124: x0 => x0.height,
      _2125: (x0,x1) => { x0.height = x1 },
      _2162: (x0,x1) => { x0.globalAlpha = x1 },
      _2170: (x0,x1) => { x0.strokeStyle = x1 },
      _2172: (x0,x1) => { x0.fillStyle = x1 },
      _2184: (x0,x1) => { x0.lineWidth = x1 },
      _2186: (x0,x1) => { x0.lineCap = x1 },
      _2194: (x0,x1) => { x0.font = x1 },
      _2196: (x0,x1) => { x0.textAlign = x1 },
      _2198: (x0,x1) => { x0.textBaseline = x1 },
      _2214: x0 => x0.width,
      _2502: (x0,x1) => { x0.dropEffect = x1 },
      _2504: (x0,x1) => { x0.effectAllowed = x1 },
      _2519: x0 => x0.dataTransfer,
      _2523: () => globalThis.window,
      _2560: x0 => x0.location,
      _2561: x0 => x0.history,
      _2585: x0 => x0.innerWidth,
      _2586: x0 => x0.innerHeight,
      _2588: x0 => x0.scrollY,
      _2595: x0 => x0.devicePixelRatio,
      _2838: x0 => x0.performance,
      _2842: x0 => x0.sessionStorage,
      _2843: x0 => x0.localStorage,
      _2851: (x0,x1) => { x0.href = x1 },
      _2857: x0 => x0.hostname,
      _2861: x0 => x0.pathname,
      _2865: x0 => x0.hash,
      _3017: x0 => x0.data,
      _3064: (x0,x1) => { x0.onmessage = x1 },
      _3389: x0 => x0.readyState,
      _3398: x0 => x0.protocol,
      _3402: (x0,x1) => { x0.binaryType = x1 },
      _3405: x0 => x0.code,
      _3406: x0 => x0.reason,
      _5073: x0 => x0.type,
      _5074: x0 => x0.target,
      _5122: x0 => x0.length,
      _5124: x0 => x0.length,
      _5128: (x0,x1) => { x0.childList = x1 },
      _5134: (x0,x1) => { x0.subtree = x1 },
      _5159: x0 => x0.nodeType,
      _5162: x0 => x0.isConnected,
      _5164: x0 => x0.parentNode,
      _5165: x0 => x0.parentElement,
      _5166: x0 => x0.childNodes,
      _5167: x0 => x0.firstChild,
      _5168: x0 => x0.lastChild,
      _5170: x0 => x0.nextSibling,
      _5173: x0 => x0.textContent,
      _5174: (x0,x1) => { x0.textContent = x1 },
      _5178: () => globalThis.document,
      _5235: x0 => x0.documentElement,
      _5251: x0 => x0.readyState,
      _5253: (x0,x1) => { x0.title = x1 },
      _5256: x0 => x0.body,
      _5269: x0 => x0.hidden,
      _5299: x0 => x0.activeElement,
      _5580: x0 => x0.tagName,
      _5582: (x0,x1) => { x0.id = x1 },
      _5583: x0 => x0.className,
      _5584: (x0,x1) => { x0.className = x1 },
      _5585: x0 => x0.classList,
      _5591: x0 => x0.scrollTop,
      _5592: (x0,x1) => { x0.scrollTop = x1 },
      _5596: x0 => x0.scrollHeight,
      _5599: x0 => x0.clientWidth,
      _5600: x0 => x0.clientHeight,
      _5605: x0 => x0.innerHTML,
      _5606: (x0,x1) => { x0.innerHTML = x1 },
      _5609: x0 => x0.children,
      _5611: x0 => x0.lastElementChild,
      _5613: x0 => x0.previousElementSibling,
      _5911: x0 => x0.clientX,
      _5912: x0 => x0.clientY,
      _5978: x0 => x0.deltaY,
      _6010: x0 => x0.key,
      _6011: x0 => x0.code,
      _6086: x0 => x0.clientX,
      _6087: x0 => x0.clientY,
      _6097: x0 => x0.length,
      _6106: x0 => x0.touches,
      _6145: x0 => x0.pointerId,
      _6370: x0 => x0.style,
      _7121: x0 => x0.length,
      _7629: x0 => x0.ok,
      _9647: (x0,x1) => { x0.cssText = x1 },
      _9655: (x0,x1) => { x0.alignItems = x1 },
      _9701: (x0,x1) => { x0.backfaceVisibility = x1 },
      _9703: (x0,x1) => { x0.background = x1 },
      _9711: (x0,x1) => { x0.backgroundColor = x1 },
      _9713: (x0,x1) => { x0.backgroundImage = x1 },
      _9717: (x0,x1) => { x0.backgroundPosition = x1 },
      _9729: (x0,x1) => { x0.backgroundSize = x1 },
      _9757: (x0,x1) => { x0.border = x1 },
      _9787: (x0,x1) => { x0.borderBottom = x1 },
      _9873: (x0,x1) => { x0.borderRadius = x1 },
      _9909: (x0,x1) => { x0.bottom = x1 },
      _9913: (x0,x1) => { x0.boxShadow = x1 },
      _9925: (x0,x1) => { x0.boxSizing = x1 },
      _9953: (x0,x1) => { x0.color = x1 },
      _10025: (x0,x1) => { x0.cursor = x1 },
      _10034: x0 => x0.display,
      _10035: (x0,x1) => { x0.display = x1 },
      _10067: (x0,x1) => { x0.flex = x1 },
      _10071: (x0,x1) => { x0.flexDirection = x1 },
      _10075: (x0,x1) => { x0.flexGrow = x1 },
      _10079: (x0,x1) => { x0.flexWrap = x1 },
      _10099: (x0,x1) => { x0.fontFamily = x1 },
      _10111: (x0,x1) => { x0.fontSize = x1 },
      _10147: (x0,x1) => { x0.fontWeight = x1 },
      _10157: (x0,x1) => { x0.gap = x1 },
      _10193: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10198: x0 => x0.height,
      _10199: (x0,x1) => { x0.height = x1 },
      _10231: (x0,x1) => { x0.inset = x1 },
      _10249: (x0,x1) => { x0.justifyContent = x1 },
      _10255: (x0,x1) => { x0.left = x1 },
      _10257: (x0,x1) => { x0.letterSpacing = x1 },
      _10267: (x0,x1) => { x0.lineHeight = x1 },
      _10277: (x0,x1) => { x0.listStyle = x1 },
      _10285: (x0,x1) => { x0.margin = x1 },
      _10293: (x0,x1) => { x0.marginBottom = x1 },
      _10303: (x0,x1) => { x0.marginLeft = x1 },
      _10307: (x0,x1) => { x0.marginTop = x1 },
      _10371: (x0,x1) => { x0.maxWidth = x1 },
      _10375: (x0,x1) => { x0.minHeight = x1 },
      _10381: (x0,x1) => { x0.minWidth = x1 },
      _10393: (x0,x1) => { x0.objectFit = x1 },
      _10411: (x0,x1) => { x0.opacity = x1 },
      _10417: (x0,x1) => { x0.outline = x1 },
      _10427: (x0,x1) => { x0.overflow = x1 },
      _10461: (x0,x1) => { x0.overflowY = x1 },
      _10475: (x0,x1) => { x0.padding = x1 },
      _10483: (x0,x1) => { x0.paddingBottom = x1 },
      _10495: (x0,x1) => { x0.paddingTop = x1 },
      _10513: (x0,x1) => { x0.perspective = x1 },
      _10515: (x0,x1) => { x0.perspectiveOrigin = x1 },
      _10523: (x0,x1) => { x0.pointerEvents = x1 },
      _10525: (x0,x1) => { x0.position = x1 },
      _10555: (x0,x1) => { x0.right = x1 },
      _10735: (x0,x1) => { x0.textAlign = x1 },
      _10751: (x0,x1) => { x0.textDecoration = x1 },
      _10817: (x0,x1) => { x0.top = x1 },
      _10821: (x0,x1) => { x0.transform = x1 },
      _10825: (x0,x1) => { x0.transformOrigin = x1 },
      _10827: (x0,x1) => { x0.transformStyle = x1 },
      _10829: (x0,x1) => { x0.transition = x1 },
      _10845: (x0,x1) => { x0.userSelect = x1 },
      _10881: (x0,x1) => { x0.whiteSpace = x1 },
      _10889: (x0,x1) => { x0.width = x1 },
      _10916: x0 => x0.zIndex,
      _10917: (x0,x1) => { x0.zIndex = x1 },
      _11257: x0 => x0.name,
      _11592: x0 => x0.top,
      _11595: x0 => x0.left,
      _11602: x0 => x0.width,
      _11604: x0 => x0.height,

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
