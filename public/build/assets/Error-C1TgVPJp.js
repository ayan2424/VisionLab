import{j as e}from"./three-vendor-DwoQ9nlI.js";import{M as l}from"./react-vendor-CCn4gBVd.js";import{b as t,B as h}from"./Primitives-DTtCIMGW.js";import{W as d}from"./wrench-BGNg2axJ.js";import{S as m}from"./shield-alert-COKnuqU4.js";import{A as p}from"./arrow-left-_RwqMhYm.js";import"./charts-vendor-BNOrYEBV.js";import"./app-B0btQtmN.js";import"./motion-vendor-Bao53qHl.js";/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const g=[["circle",{cx:"12",cy:"12",r:"10",key:"1mglay"}],["polyline",{points:"12 6 12 12 16.5 12",key:"1aq6pp"}]],i=t("Clock3",g);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const u=[["path",{d:"M12 17h.01",key:"p32p05"}],["path",{d:"M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z",key:"1mlx9k"}],["path",{d:"M9.1 9a3 3 0 0 1 5.82 1c0 2-3 3-3 3",key:"mhlwft"}]],o=t("FileQuestion",u);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const y=[["path",{d:"M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8",key:"5wwlr5"}],["path",{d:"M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z",key:"1d0kgt"}]],k=t("House",y);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const x=[["path",{d:"M6 10H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2",key:"4b9dqc"}],["path",{d:"M6 14H4a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2h-2",key:"22nnkd"}],["path",{d:"M6 6h.01",key:"1utrut"}],["path",{d:"M6 18h.01",key:"uhywen"}],["path",{d:"m13 6-4 6h6l-4 6",key:"14hqih"}]],f=t("ServerCrash",x),b={403:{title:"Access denied",message:"Check that you’re signed in with the account for this course or workspace.",icon:m},404:{title:"Page not found",message:"This link may be out of date. Go back or visit the home page to find what you need.",icon:o},419:{title:"Session expired",message:"Sign in again, then check whether your last change was saved.",icon:i},429:{title:"Too many requests",message:"Wait a moment before trying again.",icon:i},500:{title:"Something went wrong",message:"Please try again in a moment. If you were submitting work, check its status before resubmitting.",icon:f},503:{title:"Temporarily unavailable",message:"VisionLab is undergoing maintenance or a service interruption. Please check back shortly.",icon:d}};function C({status:a}){const{title:s,message:r,icon:c}=b[a]??{title:"Request unsuccessful",message:"Go back and check the request, or return to the home page.",icon:o},n=a===419||a===503;return e.jsxs("main",{className:"flex min-h-screen items-center justify-center bg-vl-bg p-5 text-vl-ink",children:[e.jsx(l,{title:s}),e.jsxs("section",{"aria-labelledby":"error-title",className:"w-full max-w-lg space-y-6 rounded-2xl bg-vl-surface p-7 shadow-xl ring-1 ring-vl-border/20 sm:p-10",children:[e.jsx(h,{}),e.jsxs("div",{className:"flex items-center gap-2 font-mono text-sm text-vl-accent",children:[e.jsx(c,{className:"h-5 w-5","aria-hidden":!0})," ",a]}),e.jsxs("div",{className:"space-y-3",children:[e.jsx("h1",{id:"error-title",className:"font-display text-3xl font-bold tracking-tight",children:s}),e.jsx("p",{className:"leading-relaxed text-vl-ink-secondary",children:r})]}),e.jsxs("div",{className:"flex flex-wrap gap-3",children:[e.jsxs("a",{className:"vl-btn-primary",href:n?"/login":"/",children:[e.jsx(k,{className:"h-4 w-4","aria-hidden":!0})," ",n?"Sign in":"Home"]}),window.history.length>1&&e.jsxs("button",{type:"button",className:"vl-btn-secondary",onClick:()=>window.history.back(),children:[e.jsx(p,{className:"h-4 w-4","aria-hidden":!0})," Go back"]})]})]})]})}export{C as default};
