function t(r){const e=r?.response?.data;if(e?.message)return e.message;const s=Object.values(e?.errors??{}).flat()[0];return typeof s=="string"?s:""}export{t as g};
