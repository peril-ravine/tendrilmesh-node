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
      _281: (x0,x1) => x0.confirm(x1),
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
      _301: (x0,x1) => x0.getAttribute(x1),
      _303: (x0,x1) => x0.item(x1),
      _305: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _314: (x0,x1) => x0.namedItem(x1),
      _334: (x0,x1) => x0.dispatchEvent(x1),
      _344: (x0,x1,x2) => x0.prompt(x1,x2),
      _350: (x0,x1) => x0.alert(x1),
      _355: (x0,x1) => x0.item(x1),
      _366: (x0,x1) => x0.getElementById(x1),
      _384: x0 => new BroadcastChannel(x0),
      _386: (x0,x1) => x0.postMessage(x1),
      _388: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._388(f,arguments.length,x0) }),
      _389: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._389(f,arguments.length,x0) }),
      _390: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._390(f,arguments.length,x0) }),
      _391: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._391(f,arguments.length,x0) }),
      _392: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._392(f,arguments.length,x0) }),
      _393: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._393(f,arguments.length,x0) }),
      _394: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._394(f,arguments.length,x0) }),
      _395: (x0,x1,x2) => x0.setProperty(x1,x2),
      _396: (x0,x1) => x0.querySelector(x1),
      _397: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _398: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._398(f,arguments.length,x0) }),
      _399: (x0,x1) => x0.closest(x1),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._401(f,arguments.length,x0) }),
      _402: (x0,x1,x2) => x0.toggle(x1,x2),
      _403: x0 => x0.disconnect(),
      _404: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._404(f,arguments.length,x0,x1) }),
      _405: x0 => new MutationObserver(x0),
      _406: () => ({}),
      _407: (x0,x1,x2) => x0.observe(x1,x2),
      _408: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._408(f,arguments.length,x0) }),
      _409: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._409(f,arguments.length,x0) }),
      _410: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._410(f,arguments.length,x0) }),
      _411: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._411(f,arguments.length,x0) }),
      _412: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._412(f,arguments.length,x0) }),
      _413: x0 => x0.now(),
      _414: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _415: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _416: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _417: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _418: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _419: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _420: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._420(f,arguments.length,x0) }),
      _421: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._421(f,arguments.length,x0) }),
      _422: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._422(f,arguments.length,x0) }),
      _423: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._423(f,arguments.length,x0) }),
      _424: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._424(f,arguments.length,x0) }),
      _425: x0 => x0.save(),
      _426: x0 => x0.clip(),
      _427: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _428: x0 => x0.restore(),
      _429: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _430: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _431: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._431(f,arguments.length,x0) }),
      _432: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._432(f,arguments.length,x0) }),
      _433: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._433(f,arguments.length,x0) }),
      _434: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._434(f,arguments.length,x0) }),
      _435: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._435(f,arguments.length,x0) }),
      _436: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._436(f,arguments.length,x0) }),
      _437: x0 => x0.getBoundingClientRect(),
      _438: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._438(f,arguments.length,x0) }),
      _439: (x0,x1) => x0.setPointerCapture(x1),
      _440: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._440(f,arguments.length,x0) }),
      _441: (x0,x1) => x0.hasPointerCapture(x1),
      _442: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._442(f,arguments.length,x0) }),
      _443: (x0,x1,x2) => x0.translate(x1,x2),
      _444: (x0,x1) => x0.rotate(x1),
      _445: (x0,x1,x2,x3,x4,x5,x6) => x0.bezierCurveTo(x1,x2,x3,x4,x5,x6),
      _446: (x0,x1) => x0.setLineDash(x1),
      _447: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._447(f,arguments.length,x0) }),
      _448: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._448(f,arguments.length,x0) }),
      _449: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._449(f,arguments.length,x0) }),
      _450: (x0,x1) => x0.remove(x1),
      _451: (x0,x1) => x0.removeAttribute(x1),
      _452: (x0,x1) => x0.contains(x1),
      _453: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._453(f,arguments.length,x0) }),
      _454: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._454(f,arguments.length,x0) }),
      _455: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._455(f,arguments.length,x0) }),
      _456: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._456(f,arguments.length,x0) }),
      _457: x0 => x0.focus(),
      _458: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _459: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._459(f,arguments.length,x0) }),
      _460: (x0,x1) => x0.querySelectorAll(x1),
      _461: (x0,x1) => x0.hasAttribute(x1),
      _462: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._462(f,arguments.length,x0) }),
      _463: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._463(f,arguments.length,x0) }),
      _464: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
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
      _477: (x0,x1) => x0.requestAnimationFrame(x1),
      _478: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._478(f,arguments.length,x0) }),
      _479: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._479(f,arguments.length,x0) }),
      _481: (module,f) => finalizeWrapper(f, function() { return module.exports._481(f,arguments.length) }),
      _482: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _483: (module,f) => finalizeWrapper(f, function() { return module.exports._483(f,arguments.length) }),
      _484: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._484(f,arguments.length,x0) }),
      _488: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._488(f,arguments.length,x0) }),
      _489: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._489(f,arguments.length,x0) }),
      _490: (x0,x1) => x0.toggle(x1),
      _491: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._491(f,arguments.length,x0) }),
      _492: (x0,x1) => x0.contains(x1),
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
      _521: (x0,x1,x2) => x0.scale(x1,x2),
      _522: (x0,x1) => x0.getComputedStyle(x1),
      _523: (x0,x1) => x0.getPropertyValue(x1),
      _524: x0 => x0.play(),
      _525: x0 => x0.pause(),
      _526: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._526(f,arguments.length,x0) }),
      _527: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._527(f,arguments.length,x0) }),
      _528: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._528(f,arguments.length,x0) }),
      _529: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._529(f,arguments.length,x0) }),
      _530: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._530(f,arguments.length,x0) }),
      _531: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._531(f,arguments.length,x0) }),
      _532: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._532(f,arguments.length,x0) }),
      _533: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._533(f,arguments.length,x0) }),
      _534: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._534(f,arguments.length,x0) }),
      _535: (x0,x1,x2) => x0.removeEventListener(x1,x2),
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
      _546: (x0,x1) => x0.removeProperty(x1),
      _547: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._547(f,arguments.length,x0) }),
      _548: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._548(f,arguments.length,x0) }),
      _549: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._549(f,arguments.length,x0) }),
      _550: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._550(f,arguments.length,x0) }),
      _551: x0 => x0.scrollIntoView(),
      _552: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._552(f,arguments.length,x0) }),
      _553: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._553(f,arguments.length,x0) }),
      _554: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._554(f,arguments.length,x0) }),
      _555: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._555(f,arguments.length,x0) }),
      _556: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._556(f,arguments.length,x0) }),
      _557: x0 => ({once: x0}),
      _558: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._558(f,arguments.length,x0) }),
      _559: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._559(f,arguments.length,x0) }),
      _560: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._560(f,arguments.length,x0) }),
      _561: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._561(f,arguments.length,x0) }),
      _562: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._562(f,arguments.length,x0) }),
      _563: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._563(f,arguments.length,x0) }),
      _564: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._564(f,arguments.length,x0) }),
      _565: (x0,x1) => x0.removeItem(x1),
      _566: x0 => new CustomEvent(x0),
      _567: (x0,x1,x2) => x0.open(x1,x2),
      _568: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._568(f,arguments.length,x0) }),
      _569: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._569(f,arguments.length,x0) }),
      _570: () => new FormData(),
      _571: (x0,x1,x2) => x0.append(x1,x2),
      _572: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._572(f,arguments.length,x0) }),
      _573: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._573(f,arguments.length,x0) }),
      _577: o => o instanceof Array,
      _587: a => a.length,
      _589: (a, i) => a[i],
      _592: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _595: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _596: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _597: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _598: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _599: o => o instanceof Uint8ClampedArray,
      _600: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _601: o => o instanceof Uint16Array,
      _602: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _603: o => o instanceof Int16Array,
      _604: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _605: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _606: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _607: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _608: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _611: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _612: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _613: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _614: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _615: (a, i) => a.push(i),
      _616: (t, s) => t.set(s),
      _618: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _620: o => o.buffer,
      _621: o => o.byteOffset,
      _622: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _623: (b, o) => new DataView(b, o),
      _624: (b, o, l) => new DataView(b, o, l),
      _625: Function.prototype.call.bind(DataView.prototype.getUint8),
      _626: Function.prototype.call.bind(DataView.prototype.setUint8),
      _627: Function.prototype.call.bind(DataView.prototype.getInt8),
      _628: Function.prototype.call.bind(DataView.prototype.setInt8),
      _629: Function.prototype.call.bind(DataView.prototype.getUint16),
      _630: Function.prototype.call.bind(DataView.prototype.setUint16),
      _631: Function.prototype.call.bind(DataView.prototype.getInt16),
      _632: Function.prototype.call.bind(DataView.prototype.setInt16),
      _633: Function.prototype.call.bind(DataView.prototype.getUint32),
      _634: Function.prototype.call.bind(DataView.prototype.setUint32),
      _635: Function.prototype.call.bind(DataView.prototype.getInt32),
      _636: Function.prototype.call.bind(DataView.prototype.setInt32),
      _641: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _642: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _643: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _644: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _645: Function.prototype.call.bind(Number.prototype.toString),
      _646: Function.prototype.call.bind(BigInt.prototype.toString),
      _647: Function.prototype.call.bind(Number.prototype.toString),
      _648: (d, digits) => d.toFixed(digits),
      _651: (d, precision) => d.toPrecision(precision),
      _686: (x0,x1) => { x0.onerror = x1 },
      _688: (x0,x1) => { x0.onload = x1 },
      _705: x0 => x0.status,
      _710: x0 => x0.responseText,
      _753: (x0,x1) => { x0.title = x1 },
      _774: (x0,x1) => { x0.innerText = x1 },
      _782: x0 => x0.offsetWidth,
      _783: x0 => x0.offsetHeight,
      _784: x0 => x0.style,
      _925: (x0,x1) => { x0.onwheel = x1 },
      _947: (x0,x1) => { x0.onpointerdown = x1 },
      _949: (x0,x1) => { x0.onpointermove = x1 },
      _981: x0 => x0.dataset,
      _987: (x0,x1) => { x0.tabIndex = x1 },
      _989: (x0,x1,x2) => { x0[x1] = x2 },
      _1037: x0 => x0.content,
      _1141: (x0,x1) => { x0.target = x1 },
      _1168: (x0,x1) => { x0.href = x1 },
      _1214: (x0,x1) => { x0.alt = x1 },
      _1216: (x0,x1) => { x0.src = x1 },
      _1240: (x0,x1) => { x0.loading = x1 },
      _1261: (x0,x1) => { x0.src = x1 },
      _1268: (x0,x1) => { x0.allow = x1 },
      _1390: (x0,x1) => { x0.src = x1 },
      _1398: (x0,x1) => { x0.preload = x1 },
      _1402: x0 => x0.currentTime,
      _1403: (x0,x1) => { x0.currentTime = x1 },
      _1404: x0 => x0.duration,
      _1405: x0 => x0.paused,
      _1420: (x0,x1) => { x0.controls = x1 },
      _1694: x0 => x0.elements,
      _1698: (x0,x1) => { x0.htmlFor = x1 },
      _1717: x0 => x0.checked,
      _1718: (x0,x1) => { x0.checked = x1 },
      _1724: x0 => x0.files,
      _1746: (x0,x1) => { x0.min = x1 },
      _1751: x0 => x0.name,
      _1752: (x0,x1) => { x0.name = x1 },
      _1756: (x0,x1) => { x0.placeholder = x1 },
      _1760: (x0,x1) => { x0.required = x1 },
      _1766: (x0,x1) => { x0.step = x1 },
      _1767: x0 => x0.type,
      _1768: (x0,x1) => { x0.type = x1 },
      _1771: x0 => x0.value,
      _1772: (x0,x1) => { x0.value = x1 },
      _1783: x0 => x0.selectionStart,
      _1806: (x0,x1) => { x0.disabled = x1 },
      _1821: (x0,x1) => { x0.type = x1 },
      _1861: x0 => x0.value,
      _1905: x0 => x0.name,
      _1906: (x0,x1) => { x0.name = x1 },
      _1908: (x0,x1) => { x0.placeholder = x1 },
      _1912: (x0,x1) => { x0.required = x1 },
      _1914: (x0,x1) => { x0.rows = x1 },
      _1920: x0 => x0.value,
      _2043: x0 => x0.content,
      _2063: x0 => x0.width,
      _2064: (x0,x1) => { x0.width = x1 },
      _2065: x0 => x0.height,
      _2066: (x0,x1) => { x0.height = x1 },
      _2112: (x0,x1) => { x0.strokeStyle = x1 },
      _2114: (x0,x1) => { x0.fillStyle = x1 },
      _2126: (x0,x1) => { x0.lineWidth = x1 },
      _2128: (x0,x1) => { x0.lineCap = x1 },
      _2136: (x0,x1) => { x0.font = x1 },
      _2138: (x0,x1) => { x0.textAlign = x1 },
      _2465: () => globalThis.window,
      _2501: x0 => x0.document,
      _2504: x0 => x0.location,
      _2505: x0 => x0.history,
      _2532: x0 => x0.scrollY,
      _2539: x0 => x0.devicePixelRatio,
      _2782: x0 => x0.performance,
      _2787: x0 => x0.localStorage,
      _2795: x0 => x0.href,
      _2796: (x0,x1) => { x0.href = x1 },
      _2802: x0 => x0.hostname,
      _2806: x0 => x0.pathname,
      _2810: x0 => x0.hash,
      _2962: x0 => x0.data,
      _3009: (x0,x1) => { x0.onmessage = x1 },
      _3334: x0 => x0.readyState,
      _3343: x0 => x0.protocol,
      _3347: (x0,x1) => { x0.binaryType = x1 },
      _3350: x0 => x0.code,
      _3351: x0 => x0.reason,
      _5018: x0 => x0.type,
      _5019: x0 => x0.target,
      _5068: x0 => x0.length,
      _5070: x0 => x0.length,
      _5074: (x0,x1) => { x0.childList = x1 },
      _5080: (x0,x1) => { x0.subtree = x1 },
      _5106: x0 => x0.nodeType,
      _5109: x0 => x0.isConnected,
      _5111: x0 => x0.parentNode,
      _5113: x0 => x0.childNodes,
      _5114: x0 => x0.firstChild,
      _5121: (x0,x1) => { x0.textContent = x1 },
      _5125: () => globalThis.document,
      _5182: x0 => x0.documentElement,
      _5184: x0 => x0.scrollingElement,
      _5194: x0 => x0.referrer,
      _5198: x0 => x0.readyState,
      _5200: (x0,x1) => { x0.title = x1 },
      _5203: x0 => x0.body,
      _5205: x0 => x0.head,
      _5527: x0 => x0.tagName,
      _5529: (x0,x1) => { x0.id = x1 },
      _5531: (x0,x1) => { x0.className = x1 },
      _5532: x0 => x0.classList,
      _5539: (x0,x1) => { x0.scrollTop = x1 },
      _5546: x0 => x0.clientWidth,
      _5547: x0 => x0.clientHeight,
      _5552: x0 => x0.innerHTML,
      _5553: (x0,x1) => { x0.innerHTML = x1 },
      _5556: x0 => x0.children,
      _5558: x0 => x0.lastElementChild,
      _5858: x0 => x0.clientX,
      _5859: x0 => x0.clientY,
      _5925: x0 => x0.deltaY,
      _5957: x0 => x0.key,
      _5958: x0 => x0.code,
      _6093: x0 => x0.pointerId,
      _7070: x0 => x0.length,
      _9597: (x0,x1) => { x0.cssText = x1 },
      _9605: (x0,x1) => { x0.alignItems = x1 },
      _9651: (x0,x1) => { x0.backfaceVisibility = x1 },
      _9653: (x0,x1) => { x0.background = x1 },
      _9661: (x0,x1) => { x0.backgroundColor = x1 },
      _9663: (x0,x1) => { x0.backgroundImage = x1 },
      _9667: (x0,x1) => { x0.backgroundPosition = x1 },
      _9679: (x0,x1) => { x0.backgroundSize = x1 },
      _9707: (x0,x1) => { x0.border = x1 },
      _9737: (x0,x1) => { x0.borderBottom = x1 },
      _9823: (x0,x1) => { x0.borderRadius = x1 },
      _9859: (x0,x1) => { x0.bottom = x1 },
      _9863: (x0,x1) => { x0.boxShadow = x1 },
      _9875: (x0,x1) => { x0.boxSizing = x1 },
      _9903: (x0,x1) => { x0.color = x1 },
      _9975: (x0,x1) => { x0.cursor = x1 },
      _9985: (x0,x1) => { x0.display = x1 },
      _10017: (x0,x1) => { x0.flex = x1 },
      _10021: (x0,x1) => { x0.flexDirection = x1 },
      _10025: (x0,x1) => { x0.flexGrow = x1 },
      _10029: (x0,x1) => { x0.flexWrap = x1 },
      _10049: (x0,x1) => { x0.fontFamily = x1 },
      _10061: (x0,x1) => { x0.fontSize = x1 },
      _10097: (x0,x1) => { x0.fontWeight = x1 },
      _10107: (x0,x1) => { x0.gap = x1 },
      _10143: (x0,x1) => { x0.gridTemplateColumns = x1 },
      _10148: x0 => x0.height,
      _10149: (x0,x1) => { x0.height = x1 },
      _10181: (x0,x1) => { x0.inset = x1 },
      _10199: (x0,x1) => { x0.justifyContent = x1 },
      _10205: (x0,x1) => { x0.left = x1 },
      _10207: (x0,x1) => { x0.letterSpacing = x1 },
      _10217: (x0,x1) => { x0.lineHeight = x1 },
      _10227: (x0,x1) => { x0.listStyle = x1 },
      _10235: (x0,x1) => { x0.margin = x1 },
      _10243: (x0,x1) => { x0.marginBottom = x1 },
      _10253: (x0,x1) => { x0.marginLeft = x1 },
      _10255: (x0,x1) => { x0.marginRight = x1 },
      _10257: (x0,x1) => { x0.marginTop = x1 },
      _10321: (x0,x1) => { x0.maxWidth = x1 },
      _10325: (x0,x1) => { x0.minHeight = x1 },
      _10331: (x0,x1) => { x0.minWidth = x1 },
      _10343: (x0,x1) => { x0.objectFit = x1 },
      _10377: (x0,x1) => { x0.overflow = x1 },
      _10425: (x0,x1) => { x0.padding = x1 },
      _10433: (x0,x1) => { x0.paddingBottom = x1 },
      _10445: (x0,x1) => { x0.paddingTop = x1 },
      _10463: (x0,x1) => { x0.perspective = x1 },
      _10465: (x0,x1) => { x0.perspectiveOrigin = x1 },
      _10473: (x0,x1) => { x0.pointerEvents = x1 },
      _10475: (x0,x1) => { x0.position = x1 },
      _10505: (x0,x1) => { x0.right = x1 },
      _10685: (x0,x1) => { x0.textAlign = x1 },
      _10701: (x0,x1) => { x0.textDecoration = x1 },
      _10767: (x0,x1) => { x0.top = x1 },
      _10771: (x0,x1) => { x0.transform = x1 },
      _10775: (x0,x1) => { x0.transformOrigin = x1 },
      _10777: (x0,x1) => { x0.transformStyle = x1 },
      _10779: (x0,x1) => { x0.transition = x1 },
      _10795: (x0,x1) => { x0.userSelect = x1 },
      _10839: (x0,x1) => { x0.width = x1 },
      _10867: (x0,x1) => { x0.zIndex = x1 },
      _11544: x0 => x0.top,
      _11547: x0 => x0.left,
      _11554: x0 => x0.width,
      _11556: x0 => x0.height,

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
