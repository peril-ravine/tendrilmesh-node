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
      _278: x0 => x0.reset(),
      _282: (x0,x1) => x0.confirm(x1),
      _285: (x0,x1) => x0.getItem(x1),
      _286: (x0,x1,x2) => x0.setItem(x1,x2),
      _287: (x0,x1) => x0.createTextNode(x1),
      _289: (x0,x1) => x0.item(x1),
      _291: (x0,x1,x2) => x0.insertBefore(x1,x2),
      _300: (x0,x1) => x0.namedItem(x1),
      _320: (x0,x1) => x0.dispatchEvent(x1),
      _330: (x0,x1,x2) => x0.prompt(x1,x2),
      _336: (x0,x1) => x0.alert(x1),
      _341: (x0,x1) => x0.item(x1),
      _352: (x0,x1) => x0.getElementById(x1),
      _370: x0 => new BroadcastChannel(x0),
      _372: (x0,x1) => x0.postMessage(x1),
      _374: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._374(f,arguments.length,x0) }),
      _375: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._375(f,arguments.length,x0) }),
      _376: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._376(f,arguments.length,x0) }),
      _377: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._377(f,arguments.length,x0) }),
      _378: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._378(f,arguments.length,x0) }),
      _379: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._379(f,arguments.length,x0) }),
      _380: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._380(f,arguments.length,x0) }),
      _381: (x0,x1) => x0.getAttribute(x1),
      _382: (x0,x1,x2) => x0.setProperty(x1,x2),
      _383: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _384: (x0,x1) => x0.querySelector(x1),
      _385: (x0,x1,x2,x3) => x0.replaceState(x1,x2,x3),
      _386: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._386(f,arguments.length,x0) }),
      _387: (x0,x1) => x0.closest(x1),
      _388: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._388(f,arguments.length,x0) }),
      _389: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._389(f,arguments.length,x0) }),
      _390: (x0,x1,x2) => x0.toggle(x1,x2),
      _391: x0 => x0.disconnect(),
      _392: (module,f) => finalizeWrapper(f, function(x0,x1) { return module.exports._392(f,arguments.length,x0,x1) }),
      _393: x0 => new MutationObserver(x0),
      _394: () => ({}),
      _395: (x0,x1,x2) => x0.observe(x1,x2),
      _396: (x0,x1) => x0.getContext(x1),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._398(f,arguments.length,x0) }),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _401: x0 => x0.now(),
      _402: (x0,x1,x2,x3,x4,x5,x6) => x0.setTransform(x1,x2,x3,x4,x5,x6),
      _403: (x0,x1,x2,x3,x4) => x0.createLinearGradient(x1,x2,x3,x4),
      _404: (x0,x1,x2) => x0.addColorStop(x1,x2),
      _405: (x0,x1,x2,x3,x4) => x0.fillRect(x1,x2,x3,x4),
      _406: x0 => x0.beginPath(),
      _407: (x0,x1,x2) => x0.moveTo(x1,x2),
      _408: (x0,x1,x2) => x0.lineTo(x1,x2),
      _409: x0 => x0.closePath(),
      _410: x0 => x0.fill(),
      _411: (x0,x1,x2,x3,x4,x5,x6) => x0.createRadialGradient(x1,x2,x3,x4,x5,x6),
      _412: (x0,x1,x2,x3,x4,x5,x6,x7) => x0.ellipse(x1,x2,x3,x4,x5,x6,x7),
      _413: (x0,x1,x2,x3) => x0.fillText(x1,x2,x3),
      _414: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._414(f,arguments.length,x0) }),
      _415: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._415(f,arguments.length,x0) }),
      _416: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._416(f,arguments.length,x0) }),
      _417: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._417(f,arguments.length,x0) }),
      _418: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._418(f,arguments.length,x0) }),
      _419: x0 => x0.stroke(),
      _420: x0 => x0.save(),
      _421: x0 => x0.clip(),
      _422: (x0,x1,x2,x3,x4) => x0.strokeRect(x1,x2,x3,x4),
      _423: x0 => x0.restore(),
      _424: (x0,x1,x2,x3,x4) => x0.quadraticCurveTo(x1,x2,x3,x4),
      _425: (x0,x1,x2,x3,x4,x5) => x0.arc(x1,x2,x3,x4,x5),
      _426: (x0,x1,x2,x3,x4,x5) => x0.roundRect(x1,x2,x3,x4,x5),
      _427: (x0,x1,x2) => x0.translate(x1,x2),
      _428: (x0,x1) => x0.rotate(x1),
      _429: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._429(f,arguments.length,x0) }),
      _430: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._430(f,arguments.length,x0) }),
      _431: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._431(f,arguments.length,x0) }),
      _432: (x0,x1) => x0.remove(x1),
      _433: (x0,x1) => x0.removeAttribute(x1),
      _434: (x0,x1) => x0.contains(x1),
      _435: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._435(f,arguments.length,x0) }),
      _436: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._436(f,arguments.length,x0) }),
      _437: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._437(f,arguments.length,x0) }),
      _438: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._438(f,arguments.length,x0) }),
      _439: x0 => x0.focus(),
      _440: (x0,x1,x2) => x0.setSelectionRange(x1,x2),
      _441: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._441(f,arguments.length,x0) }),
      _442: (x0,x1) => x0.querySelectorAll(x1),
      _443: (x0,x1) => x0.hasAttribute(x1),
      _444: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._444(f,arguments.length,x0) }),
      _445: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._445(f,arguments.length,x0) }),
      _446: (x0,x1,x2,x3) => x0.execCommand(x1,x2,x3),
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
      _459: (x0,x1) => x0.requestAnimationFrame(x1),
      _460: (x0,x1,x2,x3,x4) => x0.clearRect(x1,x2,x3,x4),
      _461: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._461(f,arguments.length,x0) }),
      _462: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._462(f,arguments.length,x0) }),
      _464: (module,f) => finalizeWrapper(f, function() { return module.exports._464(f,arguments.length) }),
      _465: (x0,x1,x2) => x0.setTimeout(x1,x2),
      _466: (module,f) => finalizeWrapper(f, function() { return module.exports._466(f,arguments.length) }),
      _467: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._467(f,arguments.length,x0) }),
      _471: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._471(f,arguments.length,x0) }),
      _472: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._472(f,arguments.length,x0) }),
      _473: (x0,x1) => x0.toggle(x1),
      _474: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._474(f,arguments.length,x0) }),
      _475: (x0,x1) => x0.contains(x1),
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
      _501: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._501(f,arguments.length,x0) }),
      _502: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._502(f,arguments.length,x0) }),
      _503: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._503(f,arguments.length,x0) }),
      _504: (x0,x1,x2) => x0.scale(x1,x2),
      _505: (x0,x1) => x0.getComputedStyle(x1),
      _506: (x0,x1) => x0.getPropertyValue(x1),
      _507: x0 => x0.play(),
      _508: x0 => x0.pause(),
      _509: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._509(f,arguments.length,x0) }),
      _510: x0 => x0.getBoundingClientRect(),
      _511: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._511(f,arguments.length,x0) }),
      _512: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._512(f,arguments.length,x0) }),
      _513: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._513(f,arguments.length,x0) }),
      _514: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._514(f,arguments.length,x0) }),
      _515: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._515(f,arguments.length,x0) }),
      _516: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._516(f,arguments.length,x0) }),
      _517: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._517(f,arguments.length,x0) }),
      _518: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._518(f,arguments.length,x0) }),
      _519: (x0,x1,x2) => x0.removeEventListener(x1,x2),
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
      _530: (x0,x1) => x0.removeProperty(x1),
      _531: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._531(f,arguments.length,x0) }),
      _532: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._532(f,arguments.length,x0) }),
      _533: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._533(f,arguments.length,x0) }),
      _534: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._534(f,arguments.length,x0) }),
      _535: x0 => x0.scrollIntoView(),
      _536: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._536(f,arguments.length,x0) }),
      _537: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._537(f,arguments.length,x0) }),
      _538: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._538(f,arguments.length,x0) }),
      _539: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._539(f,arguments.length,x0) }),
      _540: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._540(f,arguments.length,x0) }),
      _541: x0 => ({once: x0}),
      _542: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._542(f,arguments.length,x0) }),
      _543: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._543(f,arguments.length,x0) }),
      _544: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._544(f,arguments.length,x0) }),
      _545: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._545(f,arguments.length,x0) }),
      _546: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._546(f,arguments.length,x0) }),
      _547: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._547(f,arguments.length,x0) }),
      _548: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._548(f,arguments.length,x0) }),
      _549: (x0,x1) => x0.removeItem(x1),
      _550: x0 => new CustomEvent(x0),
      _551: (x0,x1,x2) => x0.open(x1,x2),
      _552: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._552(f,arguments.length,x0) }),
      _553: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._553(f,arguments.length,x0) }),
      _554: () => new FormData(),
      _555: (x0,x1,x2) => x0.append(x1,x2),
      _556: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._556(f,arguments.length,x0) }),
      _557: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._557(f,arguments.length,x0) }),
      _561: o => o instanceof Array,
      _571: a => a.length,
      _573: (a, i) => a[i],
      _576: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof ArrayBuffer) return 1;
        if (globalThis.SharedArrayBuffer !== undefined &&
            o instanceof SharedArrayBuffer) {
          return 2;
        }
        return 3;
      },
      _579: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _580: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _581: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _582: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _583: o => o instanceof Uint8ClampedArray,
      _584: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _585: o => o instanceof Uint16Array,
      _586: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _587: o => o instanceof Int16Array,
      _588: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _589: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _590: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _591: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _592: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _595: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _596: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _597: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _598: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _599: (a, i) => a.push(i),
      _600: (t, s) => t.set(s),
      _602: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _604: o => o.buffer,
      _605: o => o.byteOffset,
      _606: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _607: (b, o) => new DataView(b, o),
      _608: (b, o, l) => new DataView(b, o, l),
      _609: Function.prototype.call.bind(DataView.prototype.getUint8),
      _610: Function.prototype.call.bind(DataView.prototype.setUint8),
      _611: Function.prototype.call.bind(DataView.prototype.getInt8),
      _612: Function.prototype.call.bind(DataView.prototype.setInt8),
      _613: Function.prototype.call.bind(DataView.prototype.getUint16),
      _614: Function.prototype.call.bind(DataView.prototype.setUint16),
      _615: Function.prototype.call.bind(DataView.prototype.getInt16),
      _616: Function.prototype.call.bind(DataView.prototype.setInt16),
      _617: Function.prototype.call.bind(DataView.prototype.getUint32),
      _618: Function.prototype.call.bind(DataView.prototype.setUint32),
      _619: Function.prototype.call.bind(DataView.prototype.getInt32),
      _620: Function.prototype.call.bind(DataView.prototype.setInt32),
      _625: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _626: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _627: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _628: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _629: Function.prototype.call.bind(Number.prototype.toString),
      _630: Function.prototype.call.bind(BigInt.prototype.toString),
      _631: Function.prototype.call.bind(Number.prototype.toString),
      _632: (d, digits) => d.toFixed(digits),
      _635: (d, precision) => d.toPrecision(precision),
      _670: (x0,x1) => { x0.onerror = x1 },
      _672: (x0,x1) => { x0.onload = x1 },
      _689: x0 => x0.status,
      _694: x0 => x0.responseText,
      _737: (x0,x1) => { x0.title = x1 },
      _758: (x0,x1) => { x0.innerText = x1 },
      _766: x0 => x0.offsetWidth,
      _767: x0 => x0.offsetHeight,
      _768: x0 => x0.style,
      _965: x0 => x0.dataset,
      _971: (x0,x1) => { x0.tabIndex = x1 },
      _973: (x0,x1,x2) => { x0[x1] = x2 },
      _1021: x0 => x0.content,
      _1125: (x0,x1) => { x0.target = x1 },
      _1152: (x0,x1) => { x0.href = x1 },
      _1198: (x0,x1) => { x0.alt = x1 },
      _1200: (x0,x1) => { x0.src = x1 },
      _1224: (x0,x1) => { x0.loading = x1 },
      _1245: (x0,x1) => { x0.src = x1 },
      _1252: (x0,x1) => { x0.allow = x1 },
      _1374: (x0,x1) => { x0.src = x1 },
      _1382: (x0,x1) => { x0.preload = x1 },
      _1386: x0 => x0.currentTime,
      _1387: (x0,x1) => { x0.currentTime = x1 },
      _1388: x0 => x0.duration,
      _1389: x0 => x0.paused,
      _1404: (x0,x1) => { x0.controls = x1 },
      _1678: x0 => x0.elements,
      _1682: (x0,x1) => { x0.htmlFor = x1 },
      _1701: x0 => x0.checked,
      _1702: (x0,x1) => { x0.checked = x1 },
      _1708: x0 => x0.files,
      _1730: (x0,x1) => { x0.min = x1 },
      _1735: x0 => x0.name,
      _1736: (x0,x1) => { x0.name = x1 },
      _1740: (x0,x1) => { x0.placeholder = x1 },
      _1744: (x0,x1) => { x0.required = x1 },
      _1750: (x0,x1) => { x0.step = x1 },
      _1751: x0 => x0.type,
      _1752: (x0,x1) => { x0.type = x1 },
      _1755: x0 => x0.value,
      _1756: (x0,x1) => { x0.value = x1 },
      _1767: x0 => x0.selectionStart,
      _1790: (x0,x1) => { x0.disabled = x1 },
      _1805: (x0,x1) => { x0.type = x1 },
      _1845: x0 => x0.value,
      _1889: x0 => x0.name,
      _1890: (x0,x1) => { x0.name = x1 },
      _1892: (x0,x1) => { x0.placeholder = x1 },
      _1896: (x0,x1) => { x0.required = x1 },
      _1898: (x0,x1) => { x0.rows = x1 },
      _1904: x0 => x0.value,
      _2027: x0 => x0.content,
      _2047: x0 => x0.width,
      _2048: (x0,x1) => { x0.width = x1 },
      _2049: x0 => x0.height,
      _2050: (x0,x1) => { x0.height = x1 },
      _2098: (x0,x1) => { x0.strokeStyle = x1 },
      _2100: (x0,x1) => { x0.fillStyle = x1 },
      _2112: (x0,x1) => { x0.lineWidth = x1 },
      _2114: (x0,x1) => { x0.lineCap = x1 },
      _2122: (x0,x1) => { x0.font = x1 },
      _2124: (x0,x1) => { x0.textAlign = x1 },
      _2451: () => globalThis.window,
      _2487: x0 => x0.document,
      _2490: x0 => x0.location,
      _2491: x0 => x0.history,
      _2518: x0 => x0.scrollY,
      _2525: x0 => x0.devicePixelRatio,
      _2768: x0 => x0.performance,
      _2773: x0 => x0.localStorage,
      _2781: x0 => x0.href,
      _2782: (x0,x1) => { x0.href = x1 },
      _2788: x0 => x0.hostname,
      _2792: x0 => x0.pathname,
      _2796: x0 => x0.hash,
      _2948: x0 => x0.data,
      _2995: (x0,x1) => { x0.onmessage = x1 },
      _3320: x0 => x0.readyState,
      _3329: x0 => x0.protocol,
      _3333: (x0,x1) => { x0.binaryType = x1 },
      _3336: x0 => x0.code,
      _3337: x0 => x0.reason,
      _5004: x0 => x0.type,
      _5005: x0 => x0.target,
      _5054: x0 => x0.length,
      _5056: x0 => x0.length,
      _5060: (x0,x1) => { x0.childList = x1 },
      _5066: (x0,x1) => { x0.subtree = x1 },
      _5092: x0 => x0.nodeType,
      _5095: x0 => x0.isConnected,
      _5097: x0 => x0.parentNode,
      _5099: x0 => x0.childNodes,
      _5100: x0 => x0.firstChild,
      _5107: (x0,x1) => { x0.textContent = x1 },
      _5111: () => globalThis.document,
      _5168: x0 => x0.documentElement,
      _5170: x0 => x0.scrollingElement,
      _5180: x0 => x0.referrer,
      _5184: x0 => x0.readyState,
      _5186: (x0,x1) => { x0.title = x1 },
      _5189: x0 => x0.body,
      _5191: x0 => x0.head,
      _5515: x0 => x0.tagName,
      _5517: (x0,x1) => { x0.id = x1 },
      _5519: (x0,x1) => { x0.className = x1 },
      _5520: x0 => x0.classList,
      _5527: (x0,x1) => { x0.scrollTop = x1 },
      _5534: x0 => x0.clientWidth,
      _5535: x0 => x0.clientHeight,
      _5540: x0 => x0.innerHTML,
      _5541: (x0,x1) => { x0.innerHTML = x1 },
      _5544: x0 => x0.children,
      _5546: x0 => x0.lastElementChild,
      _5846: x0 => x0.clientX,
      _5847: x0 => x0.clientY,
      _5945: x0 => x0.key,
      _7058: x0 => x0.length,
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
      _10243: (x0,x1) => { x0.marginRight = x1 },
      _10245: (x0,x1) => { x0.marginTop = x1 },
      _10309: (x0,x1) => { x0.maxWidth = x1 },
      _10313: (x0,x1) => { x0.minHeight = x1 },
      _10319: (x0,x1) => { x0.minWidth = x1 },
      _10331: (x0,x1) => { x0.objectFit = x1 },
      _10365: (x0,x1) => { x0.overflow = x1 },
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
      _10827: (x0,x1) => { x0.width = x1 },
      _10855: (x0,x1) => { x0.zIndex = x1 },
      _11535: x0 => x0.left,
      _11542: x0 => x0.width,
      _11544: x0 => x0.height,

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
