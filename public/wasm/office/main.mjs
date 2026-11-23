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
      _34: Function.prototype.call.bind(String.prototype.toLowerCase),
      _35: s => s.toUpperCase(),
      _36: s => s.trim(),
      _39: (string, times) => string.repeat(times),
      _40: Function.prototype.call.bind(String.prototype.indexOf),
      _41: (s, p, i) => s.lastIndexOf(p, i),
      _42: (string, token) => string.split(token),
      _43: Object.is,
      _104: x0 => new Array(x0),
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
      _176: (c) =>
      queueMicrotask(() => dartInstance.exports.$invokeCallback(c)),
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
      _182: (x0,x1) => x0.test(x1),
      _185: o => o === undefined,
      _187: o => typeof o === 'function' && o[jsWrappedDartFunctionSymbol] === true,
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
      _232: x0 => new ArrayBuffer(x0),
      _237: x0 => x0.flags,
      _244: (o, p) => o[p],
      _245: (o, p, v) => o[p] = v,
      _247: () => new XMLHttpRequest(),
      _250: (x0,x1,x2) => x0.setRequestHeader(x1,x2),
      _251: (x0,x1) => x0.send(x1),
      _252: x0 => x0.send(),
      _253: (x0,x1) => x0.createElement(x1),
      _255: (x0,x1) => x0.querySelector(x1),
      _256: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._256(f,arguments.length,x0) }),
      _258: (x0,x1,x2,x3) => x0.addEventListener(x1,x2,x3),
      _260: x0 => x0.preventDefault(),
      _270: (x0,x1) => x0.appendChild(x1),
      _272: (x0,x1,x2) => x0.addEventListener(x1,x2),
      _273: (x0,x1) => x0.append(x1),
      _287: (x0,x1) => x0.getItem(x1),
      _288: (x0,x1,x2) => x0.setItem(x1,x2),
      _289: (x0,x1) => x0.querySelectorAll(x1),
      _290: (x0,x1) => x0.item(x1),
      _291: (x0,x1) => x0.getAttribute(x1),
      _293: (x0,x1,x2) => x0.setAttribute(x1,x2),
      _304: x0 => x0.remove(),
      _306: (x0,x1) => x0.confirm(x1),
      _318: (x0,x1,x2) => x0.setData(x1,x2),
      _339: x0 => new BroadcastChannel(x0),
      _340: (x0,x1) => x0.getElementById(x1),
      _354: (x0,x1) => x0.createTextNode(x1),
      _366: (x0,x1) => x0.prompt(x1),
      _379: (x0,x1) => x0.removeItem(x1),
      _380: (x0,x1,x2) => x0.open(x1,x2),
      _393: (x0,x1) => x0.postMessage(x1),
      _395: (x0,x1) => x0.querySelectorAll(x1),
      _396: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._396(f,arguments.length,x0) }),
      _397: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._397(f,arguments.length,x0) }),
      _398: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._398(f,arguments.length,x0) }),
      _399: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._399(f,arguments.length,x0) }),
      _400: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._400(f,arguments.length,x0) }),
      _656: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._656(f,arguments.length,x0) }),
      _657: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._657(f,arguments.length,x0) }),
      _658: (module,f) => finalizeWrapper(f, function(x0) { return module.exports._658(f,arguments.length,x0) }),
      _668: o => o instanceof Array,
      _678: a => a.length,
      _680: (a, i) => a[i],
      _686: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint8Array) return 1;
        return 2;
      },
      _687: (o, start, length) => new Uint8Array(o.buffer, o.byteOffset + start, length),
      _688: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int8Array) return 1;
        return 2;
      },
      _689: (o, start, length) => new Int8Array(o.buffer, o.byteOffset + start, length),
      _690: o => o instanceof Uint8ClampedArray,
      _691: (o, start, length) => new Uint8ClampedArray(o.buffer, o.byteOffset + start, length),
      _692: o => o instanceof Uint16Array,
      _693: (o, start, length) => new Uint16Array(o.buffer, o.byteOffset + start, length),
      _694: o => o instanceof Int16Array,
      _695: (o, start, length) => new Int16Array(o.buffer, o.byteOffset + start, length),
      _696: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Uint32Array) return 1;
        return 2;
      },
      _697: (o, start, length) => new Uint32Array(o.buffer, o.byteOffset + start, length),
      _698: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Int32Array) return 1;
        return 2;
      },
      _699: (o, start, length) => new Int32Array(o.buffer, o.byteOffset + start, length),
      _702: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float32Array) return 1;
        return 2;
      },
      _703: (o, start, length) => new Float32Array(o.buffer, o.byteOffset + start, length),
      _704: o => {
        if (o === null || o === undefined) return 0;
        if (o instanceof Float64Array) return 1;
        return 2;
      },
      _705: (o, start, length) => new Float64Array(o.buffer, o.byteOffset + start, length),
      _706: (a, i) => a.push(i),
      _707: (t, s) => t.set(s),
      _709: (o) => new DataView(o.buffer, o.byteOffset, o.byteLength),
      _711: o => o.buffer,
      _712: o => o.byteOffset,
      _713: Function.prototype.call.bind(Object.getOwnPropertyDescriptor(DataView.prototype, 'byteLength').get),
      _714: (b, o) => new DataView(b, o),
      _715: (b, o, l) => new DataView(b, o, l),
      _716: Function.prototype.call.bind(DataView.prototype.getUint8),
      _717: Function.prototype.call.bind(DataView.prototype.setUint8),
      _718: Function.prototype.call.bind(DataView.prototype.getInt8),
      _719: Function.prototype.call.bind(DataView.prototype.setInt8),
      _720: Function.prototype.call.bind(DataView.prototype.getUint16),
      _721: Function.prototype.call.bind(DataView.prototype.setUint16),
      _722: Function.prototype.call.bind(DataView.prototype.getInt16),
      _723: Function.prototype.call.bind(DataView.prototype.setInt16),
      _724: Function.prototype.call.bind(DataView.prototype.getUint32),
      _725: Function.prototype.call.bind(DataView.prototype.setUint32),
      _726: Function.prototype.call.bind(DataView.prototype.getInt32),
      _727: Function.prototype.call.bind(DataView.prototype.setInt32),
      _732: Function.prototype.call.bind(DataView.prototype.getFloat32),
      _733: Function.prototype.call.bind(DataView.prototype.setFloat32),
      _734: Function.prototype.call.bind(DataView.prototype.getFloat64),
      _735: Function.prototype.call.bind(DataView.prototype.setFloat64),
      _736: Function.prototype.call.bind(Number.prototype.toString),
      _737: Function.prototype.call.bind(BigInt.prototype.toString),
      _738: Function.prototype.call.bind(Number.prototype.toString),
      _777: (x0,x1) => { x0.onerror = x1 },
      _779: (x0,x1) => { x0.onload = x1 },
      _781: (x0,x1) => { x0.ontimeout = x1 },
      _791: (x0,x1) => { x0.timeout = x1 },
      _796: x0 => x0.status,
      _801: x0 => x0.responseText,
      _844: (x0,x1) => { x0.title = x1 },
      _875: x0 => x0.style,
      _1128: x0 => x0.content,
      _1259: (x0,x1) => { x0.href = x1 },
      _1788: (x0,x1) => { x0.htmlFor = x1 },
      _1842: (x0,x1) => { x0.name = x1 },
      _1846: (x0,x1) => { x0.placeholder = x1 },
      _1850: (x0,x1) => { x0.required = x1 },
      _1858: (x0,x1) => { x0.type = x1 },
      _1861: x0 => x0.value,
      _1862: (x0,x1) => { x0.value = x1 },
      _1896: (x0,x1) => { x0.disabled = x1 },
      _1911: (x0,x1) => { x0.type = x1 },
      _1951: x0 => x0.value,
      _1970: (x0,x1) => { x0.selected = x1 },
      _1972: (x0,x1) => { x0.value = x1 },
      _1974: (x0,x1) => { x0.text = x1 },
      _1998: (x0,x1) => { x0.placeholder = x1 },
      _2004: (x0,x1) => { x0.rows = x1 },
      _2010: x0 => x0.value,
      _2011: (x0,x1) => { x0.value = x1 },
      _2533: (x0,x1) => { x0.dropEffect = x1 },
      _2535: (x0,x1) => { x0.effectAllowed = x1 },
      _2550: x0 => x0.dataTransfer,
      _2554: () => globalThis.window,
      _2591: x0 => x0.location,
      _2874: x0 => x0.localStorage,
      _2882: (x0,x1) => { x0.href = x1 },
      _2892: x0 => x0.pathname,
      _5104: x0 => x0.target,
      _5152: x0 => x0.length,
      _5194: x0 => x0.parentNode,
      _5204: (x0,x1) => { x0.textContent = x1 },
      _5208: () => globalThis.document,
      _5265: x0 => x0.documentElement,
      _5286: x0 => x0.body,
      _5612: (x0,x1) => { x0.id = x1 },
      _5614: (x0,x1) => { x0.className = x1 },
      _9677: (x0,x1) => { x0.cssText = x1 },
      _9983: (x0,x1) => { x0.color = x1 },
      _10065: (x0,x1) => { x0.display = x1 },
      _10229: (x0,x1) => { x0.height = x1 },
      _10315: (x0,x1) => { x0.margin = x1 },
      _10441: (x0,x1) => { x0.opacity = x1 },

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
