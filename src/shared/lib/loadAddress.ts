/** Loads an address; `replace` keeps Back from returning to the page that sent the visitor on. */
export const loadAddress = (address: string, replace = false): void =>
{
    if (replace) window.location.replace(address);
    else window.location.assign(address);
};
